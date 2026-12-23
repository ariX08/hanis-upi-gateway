@extends('layouts.app')
@if ($merchantPreview)
    @section('back', route('admin.merchants.dashboard', ['merchant' => $merchant, 'environment' => request('environment') === 'sandbox' ? 'sandbox' : 'live']))
    @section('title', $merchant->displayName())
    @section('subtitle', 'Merchant subscription · Read-only preview')
@else
    @section('title', 'Subscription')
    @section('subtitle', 'Your plan, access dates and usage limits.')
@endif
@push('head')
    <link rel="stylesheet" href="{{ asset('css/merchant-billing.css') }}">
@endpush

@section('content')
@php
    $plan = $status === 'awaiting_payment' ? null : $subscription?->plan;
    $end = $subscription?->ends_at ?? $merchant->subscription_ends_at;
    $featureLabels = [
        'api_requests_per_minute' => 'API requests per minute',
        'webhook_history_days' => 'Webhook history (days)',
        'team_members' => 'Team members',
        'analytics' => 'Analytics',
        'sandbox' => 'Sandbox',
    ];
    $features = array_filter($featureLabels, fn ($key) => $plan?->limit($key) !== null, ARRAY_FILTER_USE_KEY);
    $usage = [
        ['Live orders', 'receipt', $service->monthUsage($merchant, 'monthly_orders'), $service->value($merchant, 'monthly_orders'), 'This month (UTC)'],
        ['Active UPI accounts', 'qr', $merchant->paymentAccounts()->where('is_active', true)->count(), $service->value($merchant, 'active_accounts'), 'Currently enabled'],
    ];
@endphp
<div class="merchant-billing">
    <section class="membership" aria-labelledby="current-plan">
        <div class="membership-main">
            <div class="membership-copy">
                <div class="membership-label"><x-icon name="star" /> Current plan</div>
                <div class="billing-inline"><h2 id="current-plan">{{ $service->plan($merchant)['name'] }}</h2><x-billing-state :value="$status" /></div>
                @if ($plan?->description)<p>{{ $plan->description }}</p>@endif
            </div>
            @unless ($merchantPreview)
                <a class="btn membership-action" href="{{ route('billing.index') }}">View plans and pay <x-icon name="arrow-right" /></a>
            @endunless
        </div>
        <dl class="membership-dates">
            @if ($subscription?->billing_interval)
                <div><dt>Billing interval</dt><dd>{{ ucfirst($subscription->billing_interval) }}</dd></div>
            @endif
            @if ($subscription?->trial_ends_at && $subscription->status === 'trialing')
                <div><dt>Trial ends</dt><dd>{{ $subscription->trial_ends_at->format('d M Y, H:i') }} UTC</dd></div>
            @endif
            @unless ($subscription?->status === 'trialing' && $subscription->trial_ends_at && $end && $subscription->trial_ends_at->equalTo($end))
                <div><dt>Access ends</dt><dd>{{ $end ? $end->copy()->utc()->format('d M Y, H:i').' UTC' : 'No expiry' }}</dd></div>
            @endunless
            @if ($merchant->subscription_ends_at && $subscription?->ends_at && ! $merchant->subscription_ends_at->equalTo($subscription->ends_at))
                <div><dt>Legacy access end date</dt><dd>{{ $merchant->subscription_ends_at->copy()->utc()->format('d M Y, H:i') }} UTC</dd></div>
            @endif
            @if ($subscription?->grace_ends_at && $status === 'grace')
                <div><dt>Grace period ends</dt><dd>{{ $subscription->grace_ends_at->format('d M Y, H:i') }} UTC</dd></div>
            @endif
        </dl>
    </section>

    <section aria-labelledby="usage-heading">
        <div class="billing-section-title"><h2 id="usage-heading">Plan usage</h2></div>
        <div class="usage-grid">
            @foreach ($usage as [$label, $icon, $used, $limit, $period])
                <article class="billing-panel usage-card">
                    <div class="billing-inline"><span class="billing-icon"><x-icon :name="$icon" /></span><h3>{{ $label }}</h3></div>
                    <div class="usage-reading"><strong>{{ number_format($used) }}</strong><span>{{ $limit === null ? 'used · No plan limit' : 'of '.number_format((int) $limit) }}</span></div>
                    @if ((int) $limit > 0)
                        <progress value="{{ min($used, (int) $limit) }}" max="{{ (int) $limit }}" aria-label="{{ $label }} used"></progress>
                    @endif
                    <p class="billing-muted">{{ $period }}</p>
                </article>
            @endforeach
        </div>
    </section>

    @if ($features)
        <section class="billing-panel" aria-labelledby="features-heading">
            <div class="billing-panel-heading"><h2 id="features-heading">Plan features</h2></div>
            <dl class="benefit-grid">
                @foreach ($features as $key => $label)
                    <div><dt>{{ $label }}</dt><dd>{{ in_array($key, ['analytics', 'sandbox'], true) ? ($plan->limit($key) ? 'Included' : 'Unavailable') : number_format((int) $plan->limit($key)) }}</dd></div>
                @endforeach
            </dl>
        </section>
    @endif
</div>
@endsection
