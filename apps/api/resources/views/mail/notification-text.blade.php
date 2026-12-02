{!! $notification->title !!}

{!! $notification->summary !!}

@foreach ($notification->details as $label => $value)
{!! $label !!}: {!! $value !!}
@endforeach

@if (filled($notification->output))
{!! $notification->output !!}

@endif
@if (filled($notification->url))
{!! $notification->urlLabel ?? 'Open HelixDeploy' !!}: {!! $notification->url !!}

@endif
You receive this because your address is on a notification channel in HelixDeploy. An organization owner or admin can change that under Notifications.
