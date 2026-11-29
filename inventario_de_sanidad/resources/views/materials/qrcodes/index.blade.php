@extends('layout.app')

@section('title', 'Códigos QR')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/components/loader.css') }}">
    <link rel="stylesheet" href="{{ asset('css/materials/qrcodes/grid.css') }}">
@endpush

@section('content')

<x-loader />

<h1>Códigos QR</h1>

@if ($storages->isEmpty())
    <p class="qr-hint">No hay códigos QR disponibles.</p>
@else
    <form action="{{ route('materials.qrcodes.print') }}" method="GET" target="_blank">
        <div class="qr-general-actions">
            <label class="qr-size-field">
                Tamaño del QR para imprimir (mm)
                <input type="number" name="size" value="{{ old('size', 40) }}" min="15" max="175" step="1" list="qr-sizes" required>
                <datalist id="qr-sizes">
                    <option value="30"></option>
                    <option value="40"></option>
                    <option value="50"></option>
                    <option value="60"></option>
                    <option value="80"></option>
                </datalist>
            </label>

            <button type="submit" class="btn btn-primary">Imprimir</button>

            <button
                type="submit"
                class="btn btn-primary"
                formaction="{{ route('materials.qrcodes.download') }}"
                formmethod="GET"
                formtarget="_self"
                formnovalidate
            >Descargar</button>
        </div>

        <p class="qr-hint">Marca los QR que quieras imprimir o descargar. Si no marcas ninguno, se usan todos.</p>

        <div class="qr-grid">
            @php
                $selected = old('ids', []);
            @endphp

            @foreach ($storages as $storage)
                @php
                    $storageName = display_name($storage->storage, DisplayCategory::STORAGE);
                    $cbStorageId = "{$storage->material_id}:{$storage->storage}";
                    $qrName = "QR: {$storageName} - {$storage->material->name}";
                @endphp

                <div class="qr-item">
                    <input type="checkbox" class="qr-select" name="ids[]"
                        value="{{ $cbStorageId }}"
                        aria-label="Seleccionar {{ $qrName }}"
                        {{ in_array($cbStorageId, $selected) ? 'checked' : '' }}
                    >

                    <img src="{{ route('materials.qrcodes.show', basename($storage->qr_path)) }}" alt="{{ $qrName }}">

                    <p>{{ $storage->material->name }}</p>
                    <p>{{ $storageName }}</p>
                </div>
            @endforeach
        </div>
    </form>
@endif

@endsection

@push('scripts')
    <script type="module" src="{{ asset('js/materials/qrcodes/grid.js') }}"></script>
@endpush