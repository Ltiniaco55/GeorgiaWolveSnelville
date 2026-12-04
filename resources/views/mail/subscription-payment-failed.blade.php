<x-mail::message>
{{ __('registration.mail.guardian_greeting', ['name' => $registration->guardian_first_name]) }}

{{ __('registration.payment_failed.intro', [
    'amount' => \App\Support\HomePricing::money($payment->amount),
    'plan' => __('registration.plan_names.'.$registration->type->value),
]) }}

{{ __('registration.payment_failed.retry') }}

@if ($invoiceUrl !== '')
{{ __('registration.payment_failed.pay_now') }}

<x-mail::button :url="$invoiceUrl">
{{ __('registration.payment_failed.button') }}
</x-mail::button>
@endif

{{ __('registration.payment_failed.contact') }}
@if ($clubEmail)
- {{ $clubEmail }}
@endif
@if ($clubPhone)
- {{ $clubPhone }}
@endif
@if (! $clubEmail && ! $clubPhone)
- [WhatsApp]({{ $clubWhatsapp }})
@endif

{{ __('registration.mail.reference') }}: {{ $registration->reference }}

{{ __('registration.mail.signoff') }}<br>
{{ config('club.name') }}
</x-mail::message>
