<x-mail::message>
<div style="text-align: center; padding: 20px 0; border-bottom: 2px solid {{ $siteSettings['themeColor'] ?? '#0f172a' }}; margin-bottom: 24px;">
    @if(!empty($logoUrl))
        <img src="{{ $logoUrl }}" alt="{{ $siteSettings['organizationName'] ?? config('app.name') }}" style="max-height: 60px; margin-bottom: 10px; display: inline-block;">
    @endif
    <h2 style="margin: 0; color: {{ $siteSettings['themeColor'] ?? '#0f172a' }}; font-size: 20px; font-family: system-ui, -apple-system, sans-serif;">
        {{ $siteSettings['organizationName'] ?? config('app.name') }}
    </h2>
    @if(!empty($siteSettings['tagline']))
        <p style="margin: 5px 0 0; color: #718096; font-size: 13px; font-family: system-ui, -apple-system, sans-serif;">
            {{ $siteSettings['tagline'] }}
        </p>
    @endif
</div>

# Academic Clearance Approved

Dear {{ $student_name }},

<p>{!! nl2br(e($intro)) !!}</p>

This notice confirms that your subjects were approved. It is not confirmation of final enrollment.

### Approved Subjects
<x-mail::table>
| Code | Title | Units |
| :--- | :--- | :--- |
@foreach($subjects as $subject)
| {{ $subject->subject->code }} | {{ $subject->subject->title }} | {{ $subject->subject->units }} |
@endforeach
</x-mail::table>

@if(!empty($tuition))
@php
    $emailCurrency = $currency_code ?? app(\App\Settings\SiteSettings::class)->getCurrency();
@endphp
### Financial Summary
<x-mail::panel>
**Total Tuition:** {{ \App\Support\Currency::format($tuition->overall_tuition ?? 0, $emailCurrency) }}
@if($downpaymentDue !== null)
<br>
**Downpayment Due:** {{ \App\Support\Currency::format($downpaymentDue, $emailCurrency) }}
@endif
</x-mail::panel>

@endif

@if($downpaymentDue !== null && $downpaymentDue > 0)
Please proceed to the Cashier's Office to settle your remaining downpayment. Check the Student Portal for your payment and enrollment details.
@elseif($downpaymentDue === 0.0)
No downpayment is due at this step. Check the Student Portal for your next enrollment step.
@else
Check the Student Portal for your next enrollment step and any payment details.
@endif

<x-mail::button :url="config('app.url')">
{{ $buttonLabel ?? 'Visit Student Portal' }}
</x-mail::button>

Best regards,<br>
{{ $siteSettings['organizationName'] ?? config('app.name') }}

<x-mail::subcopy>
    @if(!empty($siteSettings['supportEmail']) || !empty($siteSettings['supportPhone']))
        Need help? Contact us:
        @if(!empty($siteSettings['supportEmail']))<br>Email: {{ $siteSettings['supportEmail'] }}@endif
        @if(!empty($siteSettings['supportPhone']))<br>Phone: {{ $siteSettings['supportPhone'] }}@endif
    @endif
</x-mail::subcopy>
</x-mail::message>
