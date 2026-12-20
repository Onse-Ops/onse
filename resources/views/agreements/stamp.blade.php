{{-- One transparent page laid over a page of an uploaded PDF: the signers' boxes (SignaturePlacements::overlay). Sizes in points. --}}
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 0; }
        html, body { margin: 0; padding: 0; background: transparent; }
        .box { position: absolute; overflow: hidden; }
        .text { font-family: 'DejaVu Sans', sans-serif; color: #111; white-space: nowrap; }
        .italic { font-family: 'DejaVu Serif', serif; font-style: italic; color: #0b2a6f; }
    </style>
</head>
<body>
@foreach ($boxes as $box)
    <div class="box" style="left: {{ $box['left'] }}pt; top: {{ $box['top'] }}pt; width: {{ $box['width'] }}pt; height: {{ $box['height'] }}pt;">
        @if (isset($box['image']))
            <img src="{{ $box['image'] }}" alt="" style="width: {{ $box['imageWidth'] }}pt; height: {{ $box['imageHeight'] }}pt; margin-top: {{ max(0, ($box['height'] - $box['imageHeight']) / 2) }}pt;">
        @else
            <div class="text{{ $box['italic'] ? ' italic' : '' }}" style="font-size: {{ $box['fontSize'] }}pt; line-height: {{ $box['height'] }}pt;">{{ $box['text'] }}</div>
        @endif
    </div>
@endforeach
</body>
</html>
