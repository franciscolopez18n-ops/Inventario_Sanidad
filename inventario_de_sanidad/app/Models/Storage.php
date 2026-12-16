<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Illuminate\Support\Facades\Storage as FileStorage;

class Storage extends Model {
    use HasFactory;

    protected $table = 'storages';
    protected $primaryKey = null;
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'material_id',
        'storage',
        'qr_path'
    ];

    public function material(): BelongsTo {
        return $this->belongsTo(Material::class, 'material_id', 'material_id');
    }

    public function storageUse() {
        return $this->hasOne(StorageUse::class, 'material_id', 'material_id')->where('storage', $this->storage);
    }

    public function storageReserve() {
        return $this->hasOne(StorageReserve::class, 'material_id', 'material_id')->where('storage', $this->storage);
    }

    public static function generateQr(int $materialId, string $storage): string {
        $qrName = "{$materialId}_{$storage}.svg";
        $qrPath = "qrcodes/{$qrName}";

        $qrContent = QrCode::format('svg')->size(200)->generate(
            route('materials.manage.edit-qr', [
                'material' => $materialId,
                'storage'  => $storage
            ])
        );

        if (!FileStorage::disk('local')->put($qrPath, (string)$qrContent)) {
            throw new \RuntimeException("No se pudo guardar el código QR: {$qrName}.");
        }

        return $qrPath;
    }
}