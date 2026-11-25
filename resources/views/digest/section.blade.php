## {{ __('capell-mail-log::package.source_health.digest.heading') }}

{{ __('capell-mail-log::package.source_health.digest.totals', ['sent' => $digest->sent, 'failed' => $digest->failed, 'bounced' => $digest->bounced, 'complained' => $digest->complained, 'fell_back' => $digest->fellBack, 'held' => $digest->held]) }}

@if ($digest->openIncidents !== [])
    **{{ __('capell-mail-log::package.source_health.digest.open_alerts') }}**
    @foreach ($digest->openIncidents as $incident)
        - {{ $incident['source'] }}: {{ implode(', ', $incident['metrics']) }}
    @endforeach

@endif
@if ($digest->sources !== [])
    | {{ __('capell-mail-log::package.source_health.digest.source') }} | {{ __('capell-mail-log::package.source_health.digest.sent') }} | {{ __('capell-mail-log::package.source_health.digest.failed') }} | {{ __('capell-mail-log::package.source_health.digest.bounced') }} | {{ __('capell-mail-log::package.source_health.digest.complained') }} | {{ __('capell-mail-log::package.source_health.digest.fell_back') }} | {{ __('capell-mail-log::package.source_health.digest.held') }} |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
    @foreach ($digest->sources as $row)
        | {{ $row['source'] }} | {{ $row['sent'] }} | {{ $row['failed'] }} | {{ $row['bounced'] }} ({{ $row['bounce_rate'] }}%) | {{ $row['complained'] }} ({{ $row['complaint_rate'] }}%) | {{ $row['fell_back'] }} | {{ $row['held'] }} |
    @endforeach
@endif
