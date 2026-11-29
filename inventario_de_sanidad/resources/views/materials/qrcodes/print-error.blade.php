@extends('layout.app')

@section('title', 'Error al imprimir')

@push('styles')
    <style>
        .print-error-msg {
            margin: 1rem 0 1.5rem;
        }
    </style>
@endpush

@section('content')

<h1>No se puede imprimir</h1>
<p class="print-error-msg">{{ $message }}</p>
<div> {{-- este div es necesario --}}
    <button type="button" class="btn btn-danger" onclick="window.close()">Cerrar pestaña</button>
</div>

@endsection