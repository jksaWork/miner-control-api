Hello {{ $customer->name }},

A pool change was requested for miner #{{ $miner->id }} ({{ $miner->ip }}:{{ $miner->port }}).

New pool URL:    {{ $pending->new_pool_url }}
New worker name: {{ $pending->new_worker_name }}

Your confirmation code: {{ $code }}

The code expires at {{ $pending->expires_at->toDateTimeString() }} ({{ config('app.timezone') }} time) and can be used once.

If you did not request this change, do not share the code and change your password.
