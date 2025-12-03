<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\FirebaseRestService;
use Illuminate\Support\Facades\Log;

class PesananController extends Controller
{
    protected $firebase;

    public function __construct(FirebaseRestService $firebase)
    {
        $this->firebase = $firebase;
    }

    /* -------------------------------------------------------
     |  Helper: Cari ID Kos berdasarkan nama kos
     ------------------------------------------------------- */
    private function findKosIdByName($namaKos)
    {
        Log::info("▶ Cari ID Kos berdasarkan nama: $namaKos");

        $allKos = $this->firebase->fetchCollection('rumah_kos');

        foreach ($allKos as $doc) {
            $fields = $doc['fields'];

            // Fallback kemungkinan nama field
            $nama = $fields['nama_kos']['stringValue']
                ?? $fields['nama']['stringValue']
                ?? $fields['kos']['stringValue']
                ?? null;

            Log::info("  - Bandingkan: '$namaKos' vs '$nama'");

            if ($nama && strtolower(trim($nama)) === strtolower(trim($namaKos))) {
                $id = basename($doc['name']);
                Log::info("  ✔ Ditemukan ID Kos: $id");
                return $id;
            }
        }

        Log::warning("⚠ Tidak menemukan ID Kos untuk: $namaKos");
        return null;
    }

    /* -------------------------------------------------------
     |  Helper: Cari ID Kamar berdasarkan nomor kamar
     ------------------------------------------------------- */
    private function findKamarIdByNo($idKos, $noKamar)
    {
        Log::info("▶ Cari ID Kamar '$noKamar' di Kos: $idKos");

        $kamar = $this->firebase->fetchCollection("rumah_kos/$idKos/kamar");

        foreach ($kamar as $doc) {
            $f = $doc['fields'];

            // fallback nama field
            $n = $f['no_kamar']['stringValue']
                ?? $f['kamar']['stringValue']
                ?? null;

            Log::info("  - Bandingkan: '$noKamar' vs '$n'");

            if ($n && strtolower(trim($n)) === strtolower(trim($noKamar))) {
                $id = basename($doc['name']);
                Log::info("  ✔ ID Kamar ditemukan: $id");
                return $id;
            }
        }

        Log::warning("⚠ Tidak menemukan kamar '$noKamar' di kos '$idKos'");
        return null;
    }

    public function index()
    {
        try {
            $collection = $this->firebase->fetchCollection('pesanan');
            if (!is_array($collection)) $collection = [];
        } catch (\Exception $e) {
            $collection = [];
        }

        $pesanan = [];

        foreach ($collection as $doc) {
            $pathParts = explode('/', $doc['name']);
            $idDoc = end($pathParts);

            $fields = $doc['fields'] ?? [];

            $pesanan[] = [
                'idDoc'     => $idDoc,
                'nama'      => $fields['nama']['stringValue'] ?? '-',
                'kos'       => $fields['kos']['stringValue'] ?? '-',
                'kamar'     => $fields['kamar']['stringValue'] ?? '-',
                'harga'     => isset($fields['harga']['integerValue'])
                    ? (int)$fields['harga']['integerValue']
                    : 0,
                'no_hp'     => $fields['no_hp']['stringValue'] ?? '-',
                'status'    => $fields['status']['stringValue'] ?? 'diproses',
                'timestamp' => isset($doc['fields']['timestamp']['timestampValue'])
                    ? \Carbon\Carbon::parse($doc['fields']['timestamp']['timestampValue'])->format('d M Y H:i')
                    : null,
                'foto_ktp'  => $fields['foto_ktp']['stringValue'] ?? null,
                'user_id'   => $fields['user_id']['stringValue'] ?? null,
            ];
        }

        // card summary counts
        $totalPesanan = count($pesanan);

        $totalDiproses = count(array_filter($pesanan, fn($p) => $p['status'] === 'diproses'));

        $totalDiterima = count(array_filter($pesanan, fn($p) => $p['status'] === 'diterima'));
        $totalDitolak  = count(array_filter($pesanan, fn($p) => $p['status'] === 'ditolak'));

        return view('pesanan.pesan_kamar', compact(
            'pesanan',
            'totalPesanan',
            'totalDiproses',
            'totalDiterima',
            'totalDitolak'
        ));
    }


    // Menampilkan detail pesanan
    public function detail($idDoc)
    {
        $doc = $this->firebase->fetchDocument('pesanan', $idDoc);
        $null = "kosong";

        // Pastikan field ada
        $pesanan = [
            'idDoc'     => $idDoc, // <--- ini penting
            'nama'      => $doc['fields']['nama']['stringValue'] ?? '-',
            'kos'       => $doc['fields']['kos']['stringValue'] ?? '-',
            'kamar'     => $doc['fields']['kamar']['stringValue'] ?? '-',
            'harga'     => isset($doc['fields']['harga']['integerValue']) ? (int)$doc['fields']['harga']['integerValue'] : 0,
            'no_hp'     => $doc['fields']['no_hp']['stringValue'] ?? '-',
            'status'    => $doc['fields']['status']['stringValue'] ?? 'diproses',
            'timestamp' => isset($doc['fields']['timestamp']['timestampValue'])
                ? \Carbon\Carbon::parse($doc['fields']['timestamp']['timestampValue'])->format('d M Y H:i')
                : null,
            'foto_ktp'  => $doc['fields']['foto_ktp']['stringValue'] ?? null,
            'user_id'   => $doc['fields']['user_id']['stringValue'] ?? null,
        ];

        return view('pesanan.update_pesan_kamar', compact('pesanan'));
    }

    // Method untuk update status pesanan

    public function update(Request $request, $idDoc)
    {
        $request->validate([
            'status' => 'required|in:diproses,diterima,ditolak',
        ]);

        $status = $request->input('status');

        try {
            // Update status pesanan
            $this->firebase->updateFields('pesanan', $idDoc, [
                'status' => $status
            ]);

            // Ambil pesanan terbaru
            $pesanan = $this->firebase->fetchDocument('pesanan', $idDoc);
            if (!$pesanan) {
                return back()->with('error', 'Data pesanan tidak ditemukan.');
            }

            $fields = $pesanan['fields'];
            Log::info('Fields Pesanan: ', $fields);

            $namaKos = $fields['kos']['stringValue'] ?? null;
            $noKamar = $fields['kamar']['stringValue'] ?? null;

            // Cari ID kos & kamar
            $idKos = $this->findKosIdByName($namaKos);
            $idKamar = $idKos ? $this->findKamarIdByNo($idKos, $noKamar) : null;

            // Jika diterima → ubah kamar menjadi terisi
            if ($status === 'diterima' && $idKos && $idKamar) {
                $this->firebase->updateFields("rumah_kos/$idKos/kamar", $idKamar, [
                    'status' => 'terisi',
                    'updated_at' => $this->firebase->fsTimestamp(now())
                ]);

                Log::info("✔ Status kamar berhasil diperbarui → terisi");
            }

            return redirect()->route('admin.pesanan.detail', $idDoc)
                ->with('success', 'Status pesanan berhasil diperbarui.');
        } catch (\Exception $e) {
            return redirect()->route('admin.pesanan.detail', $idDoc)
                ->with('error', 'Gagal memperbarui status: ' . $e->getMessage());
        }
    }


    // Hapus pesanan
    public function delete($idDoc)
    {
        $this->firebase->deleteDocument('pesanan', $idDoc);
        return redirect()->route('admin.pesanan.index')->with('success', 'Pesanan berhasil dihapus');
    }
}
