{{--
    Commit messages, branch names and command output are written by other people. Inside
    <pre> they are shown as they are: Markdown in them cannot become links or images.
--}}
<x-mail::message>
# {{ $notification->title }}

<pre style="margin: 0 0 24px; font-family: inherit; font-size: 16px; line-height: 1.5; white-space: pre-wrap; word-break: break-word;">{{ $notification->summary }}</pre>

@if ($notification->details !== [])
<table role="presentation" style="width: 100%; margin: 0 0 24px;">
@foreach ($notification->details as $label => $value)
<tr><td style="width: 110px; padding: 4px 12px 4px 0; vertical-align: top; color: #718096;">{{ $label }}</td><td style="padding: 4px 0; vertical-align: top;"><pre style="margin: 0; font-family: inherit; white-space: pre-wrap; word-break: break-word;">{{ $value }}</pre></td></tr>
@endforeach
</table>
@endif

@if (filled($notification->output))
<pre style="margin: 0 0 24px; padding: 12px; background: #f4f4f5; border-radius: 4px; font-size: 12px; line-height: 1.5; white-space: pre-wrap; word-break: break-word;">{{ $notification->output }}</pre>
@endif

@if (filled($notification->url))
<x-mail::button :url="$notification->url">
{{ $notification->urlLabel ?? 'Open HelixDeploy' }}
</x-mail::button>
@endif

You receive this because your address is on a notification channel in HelixDeploy. An organization owner or admin can change that under Notifications.
</x-mail::message>
