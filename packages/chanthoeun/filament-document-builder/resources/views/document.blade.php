<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Document</title>

    <style>
        body {
            font-family: "Khmer OS Siemreap", "Times New Roman", sans-serif;
            margin: 0;
            padding: 0;
            color: #000;
            font-size: 14px;
            line-height: 1.5;
        }

        .document-container {
            width: 100%;
        }

        * {
            box-sizing: border-box;
        }

        /* Inline editor font selections take precedence over these optional classes. */
        .khmer-body { font-family: "Khmer OS Siemreap"; }
        .khmer-moul { font-family: "Khmer OS Muol Light"; }

        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .font-bold { font-weight: bold; }
        .text-xl { font-size: 1.25rem; }
        .text-2xl { font-size: 1.5rem; }
        .mt-4 { margin-top: 1rem; }
        .mb-4 { margin-bottom: 1rem; }
        .w-full { width: 100%; }

        table {
            width: 100%;
            border-spacing: 0;
        }

        table[border="1"],
        table[style*="collapse"] {
            border-collapse: collapse;
        }

        th, td {
            padding: 5px;
            vertical-align: top;
        }

        [style*="border-radius"] {
            border-collapse: separate !important;
        }

        img {
            max-width: 100%;
            height: auto;
        }
    </style>
</head>

<body>
<div class="document-container">
    {!! $htmlContent !!}
</div>
</body>
</html>
