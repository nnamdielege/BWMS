<x-mail::message>
# {{ $heading }}

{{ $intro }}

@foreach ($lists as $title => $items)
**{{ $title }}**

@foreach ($items as $item)
- {{ $item }}
@endforeach

@endforeach
<x-mail::button :url="$url">
Open the Sync screen
</x-mail::button>

Nothing has been changed in BWMS or Ordermentum by this email.
</x-mail::message>
