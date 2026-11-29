<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Imprimir QR</title>
    <style>
        @page {
            size: A4;
            margin: 10mm;
        }

        * { box-sizing: content-box; }

        body {
            margin: 0;
            font-family: sans-serif;
        }

        .sheet {
            --qr-size: {{ (int) $size }}mm;

            /* el texto crece con el QR, con un mínimo para que siga siendo legible */
            --name-size: max(6pt, calc(var(--qr-size) * 0.09));
            --storage-size: max(5pt, calc(var(--qr-size) * 0.07));

            display: flex;
            flex-wrap: wrap;
            gap: 2mm;
            max-width: 190mm;   /* ancho útil de un A4 con margen de 10mm */
            margin: 10mm auto;  /* solo en pantalla, ver @media print */
        }

        .qr-item {
            width: var(--qr-size);
            padding: 6mm;
            border: 0.2mm dashed #999;
            text-align: center;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .qr-item img {
            display: block;
            width: var(--qr-size);
            height: var(--qr-size);
        }

        .name {
            margin-top: calc(var(--qr-size) * 0.12);
            font-size: var(--name-size);
            font-weight: bold;
            text-wrap: balance;
        }

        .storage {
            font-size: var(--storage-size);
            color: #555;
        }

        .name,
        .storage {
            line-height: 1.2;
            overflow-wrap: break-word;
            hyphens: auto;
            hyphenate-limit-chars: 10 4 4;
        }

        @media print {
            .sheet { margin: 0; max-width: none; }
        }
    </style>
</head>
<body>
    <div class="sheet">
        @foreach ($storages as $storage)
            <div class="qr-item">
                <img src="{{ route('materials.qrcodes.show', basename($storage->qr_path)) }}" alt="">
                <div class="name">{{ $storage->material->name }}</div>
                <div class="storage">{{ display_name($storage->storage, DisplayCategory::STORAGE) }}</div>
            </div>
        @endforeach
    </div>
    <script>
        window.addEventListener('load', () => {
            window.addEventListener('afterprint', () => window.close());
            window.print();
        });
    </script>
</body>
</html>