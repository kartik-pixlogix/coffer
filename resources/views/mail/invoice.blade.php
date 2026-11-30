<x-mail::message>
Hello {{ $client }},

@if ($kind === 'quote')
Please find attached quote **{{ $number }}** from {{ $company }} for **{{ $total }}**.@if ($validUntil) It’s valid until {{ $validUntil }}.@endif

@elseif ($kind === 'invoice')
Please find attached invoice **{{ $number }}** from {{ $company }} for **{{ $total }}**, due on {{ $due }}.

@else
@if ($overdueDays > 0)
Invoice **{{ $number }}** from {{ $company }} was due on {{ $due }}, {{ $overdueDays }} {{ $overdueDays === 1 ? 'day' : 'days' }} ago. **{{ $balance }}** is still outstanding.
@else
A friendly reminder that invoice **{{ $number }}** from {{ $company }} for **{{ $balance }}** is due on {{ $due }}.
@endif

@endif
@if ($link)
<x-mail::button :url="$link">
Pay {{ $balance }} online
</x-mail::button>

@endif
@if ($kind === 'reminder')
The invoice is attached. If you’ve already paid, thank you, and please ignore this reminder.
@else
The PDF is attached. Reply to this email with any questions.
@endif

Regards,<br>
{{ $company }}
</x-mail::message>
