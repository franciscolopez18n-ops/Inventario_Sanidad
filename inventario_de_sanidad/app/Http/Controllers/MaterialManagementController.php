<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Constants\AlertType;
use App\Contracts\StockStorage;
use App\Mail\LowStockAlert;
use App\Models\Material;
use App\Models\Storage;
use App\Models\StorageAssignment;
use App\Models\StorageUse;
use App\Models\StorageReserve;
use App\Models\Modification;
use App\Models\User;
use DisplayCategory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage as FileStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;

class MaterialManagementController extends Controller {
    private const EDIT_CONFIG = [
        'admin' => [
            'view' => 'materials.manage.edit',
            'relation' => 'storages'
        ],
        'teacher' => [
            'view' => 'materials.manage.subtract',
            'relation' => 'storageUse'
        ]
    ];

    public function manageIndex() {
        return view('materials.manage.index', ['materials' => Material::orderBy('material_id')->get()]);
    }

    // 404 automático por el route model binding
    public function edit(Material $material) {
        $role = auth()->user()->user_type;
        $config = self::EDIT_CONFIG[$role];

        return view($config['view'])
            ->with('material', $material)
            ->with('storages', $material->{$config['relation']});
    }

    // 404 por firstOrFail() sobre la relación (también valida que el storage es de este material)
    public function editQr(Material $material, string $storage) {
        $role = auth()->user()->user_type;
        $config = self::EDIT_CONFIG[$role];

        return view($config['view'])
            ->with('material', $material)
            ->with('storages', collect([$material
                ->{$config['relation']}()
                ->where('storage', $storage)
                ->firstOrFail()
            ]));
    }

    // Actualiza los datos de un material y/o su almacenamiento
    public function update(Material $material, Request $request) {
        $storageKeys = array_keys($request->except(['name', 'description', 'image', 'remove_image', '_token', '_method']));
    
        // Reglas y mensajes de validación de la información del material
        $rules = [
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('materials', 'name')->ignore($material->material_id, 'material_id'),
            ],
            'description' => 'required|string|max:255',
            'image'       => 'nullable|image|mimes:jpeg,png|max:4096',
        ];
    
        $messages = [
            'name.required'        => 'Debes introducir el nombre del material.',
            'name.max'             => 'El nombre no puede superar 60 caracteres.',
            'name.unique'          => 'Ya existe un material con ese nombre.',
            'description.required' => 'Debes introducir la descripción del material.',
            'description.max'      => 'La descripción no puede superar 255 caracteres.',
            'image.image'          => 'El archivo debe ser una imagen.',
            'image.mimes'          => 'Solo se aceptan jpeg o png.',
            'image.max'            => 'La imagen no puede superar 4 MB.',
        ];
    
        // Reglas y mensajes de validación de la información del almacenamiento
        foreach ($storageKeys as $storage) {
            $rules["$storage.use_units"]         = 'required|integer|min:0';
            $rules["$storage.use_min_units"]     = 'required|integer|min:0';
            $rules["$storage.use_cabinet"]       = 'required|integer|min:1';
            $rules["$storage.use_shelf"]         = 'required|integer|min:1';
            $rules["$storage.use_drawer"]        = [
                'required', 'integer', 'min:1',
                Rule::unique('storage_use', 'drawer')
                    ->where(fn ($query) => $query
                        ->where('storage', $storage)
                        ->where('cabinet', $request->input("$storage.use_cabinet"))
                        ->where('shelf', $request->input("$storage.use_shelf")))
                    ->ignore($material->material_id, 'material_id'),
            ];
            $rules["$storage.reserve_units"]     = 'required|integer|min:0';
            $rules["$storage.reserve_min_units"] = 'required|integer|min:0';
            $rules["$storage.reserve_cabinet"]   = 'required|string';
            $rules["$storage.reserve_shelf"]     = 'required|integer|min:1';
    
            $messages["$storage.use_units.required"]         = 'La cantidad de uso es obligatoria.';
            $messages["$storage.use_units.integer"]          = 'La cantidad de uso debe ser un número entero.';
            $messages["$storage.use_units.min"]              = 'La cantidad de uso no puede ser negativa.';
            $messages["$storage.use_min_units.required"]     = 'La cantidad mínima de uso es obligatoria.';
            $messages["$storage.use_min_units.integer"]      = 'La cantidad mínima de uso debe ser un número entero.';
            $messages["$storage.use_min_units.min"]          = 'La cantidad mínima de uso no puede ser negativa.';
            $messages["$storage.use_cabinet.required"]       = 'El armario de uso es obligatorio.';
            $messages["$storage.use_cabinet.integer"]        = 'El armario de uso debe ser un número entero.';
            $messages["$storage.use_cabinet.min"]            = 'El armario de uso debe ser mayor que 0.';
            $messages["$storage.use_shelf.required"]         = 'La balda de uso es obligatoria.';
            $messages["$storage.use_shelf.integer"]          = 'La balda de uso debe ser un número entero.';
            $messages["$storage.use_shelf.min"]              = 'La balda de uso debe ser mayor que 0.';
            $messages["$storage.use_drawer.required"]        = 'El cajón de uso es obligatorio.';
            $messages["$storage.use_drawer.integer"]         = 'El cajón de uso debe ser un número entero.';
            $messages["$storage.use_drawer.min"]             = 'El cajón de uso debe ser mayor que 0.';
            $messages["$storage.use_drawer.unique"]          = 'El cajón ya está ocupado por otro material.';
            $messages["$storage.reserve_units.required"]     = 'La cantidad de reserva es obligatoria.';
            $messages["$storage.reserve_units.integer"]      = 'La cantidad de reserva debe ser un número entero.';
            $messages["$storage.reserve_units.min"]          = 'La cantidad de reserva no puede ser negativa.';
            $messages["$storage.reserve_min_units.required"] = 'La cantidad mínima de reserva es obligatoria.';
            $messages["$storage.reserve_min_units.integer"]  = 'La cantidad mínima de reserva debe ser un número entero.';
            $messages["$storage.reserve_min_units.min"]      = 'La cantidad mínima de reserva no puede ser negativa.';
            $messages["$storage.reserve_cabinet.required"]   = 'El armario de reserva es obligatorio.';
            $messages["$storage.reserve_shelf.required"]     = 'La balda de reserva es obligatoria.';
            $messages["$storage.reserve_shelf.integer"]      = 'La balda de reserva debe ser un número entero.';
            $messages["$storage.reserve_shelf.min"]          = 'La balda de reserva debe ser mayor que 0.';
        }
    
        // Validación
        $validated = $request->validate($rules, $messages);
    
        $oldImagePath = $material->image_path;
        $newImagePath = null;
        $shouldDeleteImage = false;
    
        try {
            $updated = false;

            // En caso de que se haya adjuntado una nueva imagen, la intentamos guardar y obtener su ruta para la BD
            if ($request->hasFile('image')) {
                $newImagePath = $request->file('image')->store('materials', 'public');

                if ($newImagePath === false) {
                    throw new \RuntimeException('No se pudo guardar la imagen.');
                }
            }

            $shouldDeleteImage = ($request->boolean('remove_image') && $oldImagePath)
                || ($newImagePath && $oldImagePath); // protección en caso de manipulación de frontend: remove_image=false + newImagePath=!null -> nunca se borra la imagen antigua
    
            DB::transaction(function () use (
                &$updated,
                $material,
                $validated,
                $newImagePath,
                $oldImagePath,
                $shouldDeleteImage,
                $storageKeys
            ) {
                $imageWasUpdated = $newImagePath || $shouldDeleteImage; // nueva imagen de estreno o actualización de la imagen actual
                // Actualizar información del material solo si cambió
                if (
                    $validated['name'] !== $material->name ||
                    $validated['description'] !== $material->description ||
                    $imageWasUpdated
                ) {
                    $updated = true;
    
                    $material->update([
                        'name'        => $validated['name'],
                        'description' => $validated['description'],
                        'image_path'  => $imageWasUpdated ? $newImagePath : $oldImagePath,
                    ]);
                }
    
                // Actualizar la información del almacenamiento en cada almacén solo si cambió 
                foreach ($storageKeys as $storage) {
                    $data = $validated[$storage] ?? null;
    
                    $useRecord = StorageUse::where('material_id', $material->material_id)->where('storage', $storage)->first();
                    $reserveRecord = StorageReserve::where('material_id', $material->material_id)->where('storage', $storage)->first();
    
                    if (!$data || !$useRecord || !$reserveRecord) continue;
    
                    $storageChanged =
                        $data['use_units']         != $useRecord->units    ||
                        $data['use_min_units']     != $useRecord->min_units ||
                        $data['use_cabinet']       != $useRecord->cabinet  ||
                        $data['use_shelf']         != $useRecord->shelf    ||
                        $data['use_drawer']        != $useRecord->drawer   ||
                        $data['reserve_units']     != $reserveRecord->units    ||
                        $data['reserve_min_units'] != $reserveRecord->min_units ||
                        $data['reserve_cabinet']   != $reserveRecord->cabinet  ||
                        $data['reserve_shelf']     != $reserveRecord->shelf;
    
                    if (!$storageChanged) continue;
    
                    $updated = true;
    
                    $differenceUse     = $data['use_units']     - $useRecord->units;
                    $differenceReserve = $data['reserve_units'] - $reserveRecord->units;
    
                    StorageUse::where('material_id', $material->material_id)
                        ->where('storage', $storage)
                        ->update([
                            'units'     => $data['use_units'],
                            'min_units' => $data['use_min_units'],
                            'cabinet'   => $data['use_cabinet'],
                            'shelf'     => $data['use_shelf'],
                            'drawer'    => $data['use_drawer'],
                        ]);
    
                    StorageReserve::where('material_id', $material->material_id)
                        ->where('storage', $storage)
                        ->update([
                            'units'     => $data['reserve_units'],
                            'min_units' => $data['reserve_min_units'],
                            'cabinet'   => $data['reserve_cabinet'],
                            'shelf'     => $data['reserve_shelf'],
                        ]);
    
                    // Registrar cambios en el stock en el historial de modificaciones
                    $this->logStockModification($useRecord->getAssignment(), $differenceUse);
                    $this->logStockModification($reserveRecord->getAssignment(), $differenceReserve);
                }
            });
    
            if (!$updated) {
                return back()->withPush(AlertType::INFO, 'No hay nada que actualizar.');
            }
    
        } catch (\Exception $e) {
            if ($newImagePath && FileStorage::disk('public')->exists($newImagePath)) {
                FileStorage::disk('public')->delete($newImagePath);
            }
    
            return back()->withInput()->withPush(AlertType::ERROR, 'Error al actualizar: ' . $e->getMessage());
        }

        // En caso de que las unidades bajen del umbral mínimo permitido, enviamos un aviso a los administradores
        // Nota: es necesario repetir aquí el bucle de antes para leer los valores actualizados
        foreach ($storageKeys as $storage) {
            $useRecord    = StorageUse::where('material_id', $material->material_id)->where('storage', $storage)->first();
            $reserveRecord = StorageReserve::where('material_id', $material->material_id)->where('storage', $storage)->first();

            $storageName = display_name($storage, DisplayCategory::STORAGE);
            try {
                if ($useRecord) $this->checkUnits($useRecord);
            } catch (\Swift_SwiftException $e) {
                flash_push(
                    AlertType::WARNING,
                    "Stock bajo en {$storageName} USO, no se pudo enviar el correo de advertencia correspondiente a los administradores: {$e->getMessage()}."
                );
            }

            try {
                if ($reserveRecord) $this->checkUnits($reserveRecord);
            } catch (\Swift_SwiftException $e) {
                flash_push(
                    AlertType::WARNING,
                    "Stock bajo en {$storageName} RESERVA, no se pudo enviar el correo de advertencia correspondiente a los administradores: {$e->getMessage()}."
                );
            }
        }

        if ($shouldDeleteImage) {
            FileStorage::disk('public')->delete($oldImagePath);
        }

        return back()->withPush(AlertType::SUCCESS, 'Material actualizado correctamente.');
    }

    // Resta unidades del almacenamiento de uso de un material.
    public function subtract(Request $request, Material $material) {
        $storageKeys = array_keys(array_filter(
            $request->except(['_token', '_method']),
            fn ($data) => !empty($data['subtract_units'])
        ));

        if (empty($storageKeys)) {
            return back()->withPush(AlertType::INFO, 'No hay nada que actualizar.');
        }

        $useRecords = $material->storageUse()
            ->whereIn('storage', $storageKeys)
            ->get()
            ->keyBy('storage');

        $rules = [];
        $messages = [];
        foreach ($storageKeys as $storage) {
            $useRecord = $useRecords->get($storage);

            if (empty($useRecord)) {
                return back()->withPush(AlertType::ERROR, 'El material no está almacenado en ' . display_name($storage, DisplayCategory::STORAGE) . '.');
            }

            $currentUnits = $useRecord->units;

            $rules["$storage.subtract_units"] = "integer|min:1|max:{$currentUnits}";

            $messages["$storage.subtract_units.min"] = 'Debes sustraer al menos 1 unidad.';
            $messages["$storage.subtract_units.integer"] = 'La cantidad debe ser un número entero.';
            $messages["$storage.subtract_units.max"] = "Solo hay {$currentUnits} unidades disponibles en uso.";
        }
    
        $validated = $request->validate($rules, $messages);

        try {
            DB::transaction(function () use ($material, $validated, $useRecords) {
                foreach ($useRecords as $storage => $useRecord) {
                    $subtractedUnits = $validated[$storage]['subtract_units'];

                    StorageUse::where('material_id', $material->material_id)
                        ->where('storage', $storage)
                        ->decrement('units', $subtractedUnits);
                    
                    $this->logStockModification($useRecord->getAssignment(), -$subtractedUnits);
                }
            });
        } catch (\Exception $e) {
            return back()->withPush(AlertType::ERROR, 'Error al modificar el almacenamiento: ' . $e->getMessage());
        }

        $useRecords = $material->storageUse()
            ->whereIn('storage', $storageKeys)
            ->get()
            ->keyBy('storage');

        foreach ($useRecords as $storage => $useRecord) {
            try {
                $this->checkUnits($useRecord);
            } catch (\Swift_SwiftException $e) {
                $storageName = display_name($storage, DisplayCategory::STORAGE);

                flash_push(
                    AlertType::WARNING,
                    "Stock bajo en {$storageName} USO, no se pudo enviar el correo de advertencia correspondiente a los administradores: {$e->getMessage()}."
                );
            }
        }

        return back()->withPush(AlertType::SUCCESS, "Almacenamiento actualizado correctamente.");
    }

    // Elimina un material y su almacenamiento
    public function destroy(Material $material) {
        try {
            // Verifica si el material aún existe en la base de datos mediante su ID
            if (!Material::find($material->material_id)) {
                // Si no existe (puede haber sido eliminado previamente), muestra advertencia
                return back()->withPush(AlertType::WARNING, 'El material no existe o ya ha sido eliminado.');
            }

            // Elimina la imagen del material
            $path = $material->image_path;
            if (!empty($path)) {
                FileStorage::disk('public')->delete($path);
            }

            // Elimina las imágenes de los QR asociados al material
            foreach ($material->storages as $storage) {
                if ($storage->qr_path) {
                    FileStorage::disk('local')->delete($storage->qr_path);
                }
            }

            $material->delete();

            return back()->withPush(AlertType::SUCCESS, 'Material eliminado correctamente.');

        } catch (\Exception $e) {
            return back()->withPush(AlertType::ERROR, 'Error al eliminar el material: ' . $e->getMessage());
        }
    }

    public function create() {
        return view('materials.create');
    }

    public function store() {
        // Decodifica la cookie desde JSON a un array asociativo. Si no es válido, usa un array vacío que será rechazado.
        // Los métodos de Laravel esperan cookies encriptadas por ellos mismos, por lo que hay que leerla en crudo
        $batch = json_decode(urldecode($_COOKIE['materialFormBatch'] ?? '[]'), true);
        
        if (empty($batch)) {
            return back()->withPush(AlertType::ERROR, 'No hay materiales añadidos en el lote para dar de alta.');
        }

        // Comprobaciones de seguridad por si el frontend fue manipulado + validaciones adicionales.
        
        $allMessages = [];
        $validatedBatch = [];
        foreach ($batch as $material) {
            $duplicateMessages = [];

            $rules = [
                'name' => [
                    'bail', 'required', 'string', 'max:60',
                    function ($attribute, $value, $fail) use (&$duplicateMessages) {
                        if (DB::table('materials')->where('name', $value)->exists()) {
                            $message = "Ya existe un material con el nombre {$value}.";
                            $duplicateMessages[] = $message;
                            $fail($message);
                        }
                    },
                ],
                'description' => 'required|string|max:255',
                'temp_image_path' => ['present', 'nullable', 'string', 'regex:#^temp/' . Auth::id() . '/[\w-]+\.(?i:jpe?g|png)$#'],
                'storages' => 'required|array:CAE,odontology',
            ];

            $storageGroups = is_array($material['storages'] ?? null) ? $material['storages'] : [];
            foreach ($storageGroups as $storage => $group) {
                $rules["storages.$storage.units_use"] = 'required|integer|min:0';
                $rules["storages.$storage.min_units_use"] = 'required|integer|min:0';
                $rules["storages.$storage.cabinet_use"] = 'required|integer|min:1';
                $rules["storages.$storage.shelf_use"] = 'required|integer|min:1';
                $rules["storages.$storage.drawer_use"] = [
                    'bail', 'required', 'integer', 'min:1',
                    function ($attribute, $value, $fail) use ($group, $storage, &$duplicateMessages) {
                        $cabinet = $group['cabinet_use'] ?? null;
                        $shelf = $group['shelf_use'] ?? null;

                        $isLocationOccupied = DB::table('storage_use')
                            ->where('storage', $storage)
                            ->where('cabinet', $cabinet)
                            ->where('shelf', $shelf)
                            ->where('drawer', $value)
                            ->exists();

                        if ($isLocationOccupied) {
                            $location = "{$cabinet}-{$shelf}-{$value}";
                            $message = "El cajón {$location} está ocupado en " . display_name($storage, DisplayCategory::STORAGE) . ".";

                            $duplicateMessages[] = $message;
                            $fail($message);
                        }
                    },
                ];
                $rules["storages.$storage.units_reserve"] = 'required|integer|min:0';
                $rules["storages.$storage.min_units_reserve"] = 'required|integer|min:0';
                $rules["storages.$storage.cabinet_reserve"] = 'required|string|max:30';
                $rules["storages.$storage.shelf_reserve"] = 'required|integer|min:1';
            }

            $validator = validator($material, $rules);

            if ($validator->fails()) {
                if (empty($duplicateMessages)) {
                    // Respuesta genérica en caso de frontend manipulado.
                    return back()->withPush(AlertType::ERROR, 'Los datos del lote no son válidos.');
                }

                array_push($allMessages, ...$duplicateMessages);
            } else {
                $validatedBatch[] = $validator->validated();
            }
        }

        if (!empty($allMessages)) {
            return back()->withPush(AlertType::ERROR, ...array_unique($allMessages));
        }

        $files = [];
        try {
            DB::transaction(function () use ($validatedBatch, &$files) {
                foreach ($validatedBatch as $materialData) {
                    $imagePath = null;
                    if ($materialData["temp_image_path"]) {
                        $imagePath = 'materials/' . basename($materialData['temp_image_path']);

                        if (!FileStorage::disk('public')->copy($materialData["temp_image_path"], $imagePath)) {
                            throw new \RuntimeException('No se pudieron procesar las imágenes.');
                        }

                        $files[] = FileStorage::disk('public')->path($imagePath);
                    }

                    $material = Material::create([
                        'name' => $materialData['name'],
                        'description' => $materialData['description'],
                        'image_path' => $imagePath,
                    ]);

                    foreach ($materialData['storages'] as $storage => $group) {
                        $qrPath = Storage::generateQr($material->material_id, $storage);
                        $files[] = FileStorage::disk('local')->path($qrPath);

                        Storage::create([
                            'material_id' => $material->material_id,
                            'storage'     => $storage,
                            'qr_path'     => $qrPath,
                        ]);

                        StorageAssignment::create([
                            'material_id'  => $material->material_id,
                            'storage'      => $storage,
                            'storage_type' => 'use',
                        ]);

                        StorageAssignment::create([
                            'material_id'  => $material->material_id,
                            'storage'      => $storage,
                            'storage_type' => 'reserve',
                        ]);

                        StorageUse::create([
                            'material_id' => $material->material_id,
                            'storage'     => $storage,
                            'units'       => $group['units_use'],
                            'min_units'   => $group['min_units_use'],
                            'cabinet'     => $group['cabinet_use'],
                            'shelf'       => $group['shelf_use'],
                            'drawer'      => $group['drawer_use'],
                        ]);

                        StorageReserve::create([
                            'material_id' => $material->material_id,
                            'storage'     => $storage,
                            'units'       => $group['units_reserve'],
                            'min_units'   => $group['min_units_reserve'],
                            'cabinet'     => $group['cabinet_reserve'],
                            'shelf'       => $group['shelf_reserve'],
                        ]);
                    }
                }
            });

        } catch (\Exception $e) {
            File::delete($files);

            return back()->withPush(AlertType::ERROR, 'Error al incorporar los materiales: ' . $e->getMessage());
        }

        Cookie::queue(Cookie::forget('materialFormBatch'));
        FileStorage::disk('public')->deleteDirectory('temp/' . Auth::id());

        return back()->withPush(AlertType::SUCCESS, 'Materiales incorporados correctamente.');
    }

    /**
     * Sube una imagen temporal y devuelve su ruta para uso posterior.
     *
     * @param Request $request  Petición HTTP que contiene la imagen enviada desde un formulario o cliente.
     * @return \Illuminate\Http\JsonResponse  Respuesta en formato JSON con la ruta temporal de la imagen.
     */
    public function uploadTemp(Request $request) {
        $validator = validator($request->all(), [
            'image' => 'required|image|mimes:jpeg,png|max:4096'
        ]);

        if ($validator->fails()) {
            return response()->noContent(422);
        }

        $tempPath = $request->file('image')->store('temp/' . Auth::id(), 'public');

        if (!$tempPath) {
            return response()->noContent(500);
        }

        return response()->json([
            'tempPath' => $tempPath
        ]);
    }

    /**
     * Registra las unidades modificadas de un material y almacenamiento específico.
     * 
     * Esta función crea un nuevo registro en la tabla de modificaciones (`modifications`)
     * para dejar constancia de un cambio en las unidades de un material en un tipo 
     * específico de almacenamiento (uso o reserva), junto con la ubicación y el usuario
     */
    private function logStockModification(StorageAssignment $assignment, int $difference) {
        if ($difference === 0) return false;

        Modification::create([
            'user_id'         => Auth::id(),
            'material_id'     => $assignment->material_id,
            'storage_type'    => $assignment->storage_type,
            'storage'         => $assignment->storage,
            'units'           => $difference,
            'action_datetime' => Carbon::now('Europe/Madrid'),
        ]);

        return true;
    }

    /**
     * Comprueba las unidades de un material en un tipo de almacenamiento.
     *
     * Si las unidades disponibles son menores que el mínimo definido, 
     * se envía una advertencia por correo electrónico al administrador.
     */
    private function checkUnits(StockStorage $record) {
        if ($record->getUnits() < $record->getMinUnits()) {
            $adminEmails = User::where('user_type', 'admin')->pluck('email');
            Mail::to($adminEmails)->send(new LowStockAlert($record->getAssignment()));
        }
    }
}
