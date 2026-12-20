{!! config('app.name') !!} report, {!! $created !!}
@foreach ($sections as $section)

{!! $section['title'] !!}
{!! str_repeat('-', mb_strlen($section['title'])) !!}
@isset($section['error'])
{!! $section['error'] !!}
@else
@forelse ($section['rows'] as $label => $count)
{!! $label !!}: {!! $count !!}
@empty
None
@endforelse
@endisset
@endforeach
