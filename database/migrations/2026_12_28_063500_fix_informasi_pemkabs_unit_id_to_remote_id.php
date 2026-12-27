<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $organizations = DB::table('organizations')
            ->whereNotNull('remote_id')
            ->where('remote_id', '!=', '')
            ->get(['id', 'remote_id']);

        $validRemoteIds = $organizations
            ->pluck('remote_id')
            ->map(fn ($value) => (string) $value)
            ->all();

        $idToRemoteMap = $organizations
            ->mapWithKeys(fn ($org) => [(string) $org->id => (string) $org->remote_id]);

        // Baris sinkronisasi SAQ sebelumnya menyimpan organizations.id alih-alih remote_id
        DB::table('informasi_pemkabs')
            ->whereNotNull('unit_id')
            ->where('unit_id', '!=', '')
            ->when(! empty($validRemoteIds), function ($query) use ($validRemoteIds) {
                $query->whereNotIn('unit_id', $validRemoteIds);
            })
            ->orderBy('id')
            ->chunkById(100, function ($documents) use ($idToRemoteMap) {
                foreach ($documents as $document) {
                    $remoteId = $idToRemoteMap->get((string) $document->unit_id);

                    if (! $remoteId) {
                        continue;
                    }

                    DB::table('informasi_pemkabs')
                        ->where('id', $document->id)
                        ->update(['unit_id' => $remoteId]);
                }
            });

        // Seragamkan nama entitas induk (remote_id 7307) agar konsisten dengan portal utama
        DB::table('organizations')
            ->where('remote_id', '7307')
            ->whereRaw('LOWER(TRIM(name)) = ?', ['pemerintah daerah kabupaten sinjai'])
            ->update(['name' => 'Pemerintah Kabupaten Sinjai']);
    }

    public function down(): void
    {
        // Normalisasi data tidak dibalik agar relasi organization() tetap mengacu ke remote_id
    }
};
