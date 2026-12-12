@props([
    'href' => null,
    'as' => 'div',
    'linked' => '',
])

{{--
    A link for someone who may follow it, and the same content without one
    for someone who may not. `linked` holds the classes only a link takes,
    such as its hover state.
--}}
@if ($href !== null)
    <a href="{{ $href }}" {{ $attributes->class([$linked]) }}>{{ $slot }}</a>
@else
    <{{ $as }} {{ $attributes }}>{{ $slot }}</{{ $as }}>
@endif
