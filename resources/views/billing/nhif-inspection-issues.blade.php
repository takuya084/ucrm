@foreach ($forms['issues'] as $item)
    <p><strong>{{ $item['name'] }}</strong>　{{ $item['what'] }}
    @foreach ($item['fixes'] as $fix)
        @if (!empty($fix['href']))<a href="{{ $fix['href'] }}">{{ $fix['label'] }}</a>@endif
    @endforeach
    </p>
@endforeach
