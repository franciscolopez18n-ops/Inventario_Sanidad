<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\Storage;
use Illuminate\Support\Facades\Storage as FileStorage;
use App\Constants\AlertType;
use ZipArchive;

class MaterialQrController extends Controller {
    public function index() {
        $storages = Storage::with('material')
            ->orderBy('storage')
            ->orderBy('material_id')
            ->get();
        
            return view('materials.qrcodes.index', compact('storages'));
    }

    public function show($file) {
        $path = storage_path('app/qrcodes/' . basename($file));

        if (!is_file($path)) {
            abort(404);
        }

        return response()->file($path, ['Content-Type' => 'image/svg+xml']);
    }

    public function download(Request $request) {
        $query = $this->getSelectedStoragesQuery($request->only('ids'));
        if (!$query) {
            return back()->withInput()
                ->withPush(AlertType::ERROR, 'Los datos no son válidos.');
        }

        $storages = $query->get();
        if ($storages->isEmpty()) {
            return back()->withInput()
                ->withPush(AlertType::INFO, 'Nada que descargar.');
        }

        $paths = $storages->map(fn ($storage) => $this->qrPath($storage));

        if ($paths->contains(fn ($path) => !file_exists($path))) {
            return back()->withInput()
                ->withPush(AlertType::ERROR, $paths->count() === 1
                    ? 'No se pudo recuperar el código QR.'
                    : 'No se pudieron recuperar todos los códigos QR.'
            );
        }

        if ($paths->count() === 1) {
            return response()->download($paths->first());
        }

        $zipPath = FileStorage::disk('private_temp')->path('qrcodes_' . Str::uuid() . '.zip');
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            return back()->withInput()->withPush(AlertType::ERROR, 'No se pudo crear el ZIP.');
        }

        foreach ($paths as $path) {
            $zip->addFile($path, basename($path));
        }

        if (!$zip->close()) {
            @unlink($zipPath);
            return back()->withInput()->withPush(AlertType::ERROR, 'No se pudo crear el ZIP.');
        }

        return response()->download($zipPath, 'qrcodes.zip')->deleteFileAfterSend(true);
    }


    public function print(Request $request) {
        $query = $this->getSelectedStoragesQuery($request->only('ids'));

        $validator = validator($request->only('size'), [
            'size'  => 'required|integer|between:15,175',
        ]);

        if ($validator->fails() || !$query) {
            return $this->printError('Los datos no son válidos.', 422);
        }

        $storages = $query->get();
        if ($storages->isEmpty()) {
            return $this->printError(
                'No hay códigos QR que imprimir. Puede que se hayan eliminado desde que abriste la página.',
                404
            );
        }

        return view('materials.qrcodes.print', [
            'storages' => $storages,
            'size' => $validator->validated()['size'],
        ]);
    }

    private function printError(string $message, int $status) {
        return response()->view('materials.qrcodes.print-error', ['message' => $message], $status);
    }

    private function getSelectedStoragesQuery(array $ids) {
        $validator = validator($ids, [
            'ids'   => 'sometimes|array',
            'ids.*' => 'string|regex:/^\d+:[\w-]+$/',
        ]);

        if ($validator->fails()) return null;
        $data = $validator->validated();

        $query = Storage::with('material')
            ->orderBy('storage')
            ->orderBy('material_id');

        if (!empty($data['ids'])) {
            $query->where(function ($q) use ($data) {
                foreach ($data['ids'] as $id) {
                    [$materialId, $storage] = explode(':', $id, 2);

                    $q->orWhere(fn ($w) => $w
                        ->where('material_id', $materialId)
                        ->where('storage', $storage));
                }
            });
        }

        return $query;
    }

    private function qrPath(Storage $storage) {
        return storage_path('app/qrcodes/' . basename($storage->qr_path));
    }
}
