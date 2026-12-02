@php
    use App\Support\When;
    $pending = $queues ? collect($queues['sizes'] ?? [])->sum(fn ($s) => (int) ($s['size'] ?? 0)) : null;
    $failed = $queues['failed'] ?? null;
    $processes = $workers->sum('processes');
    $running = collect($status['workers'] ?? [])->where('state', 'active')->count();
    $maintenance = $status['maintenance'] ?? null;
    $schedule = $status['schedule'] ?? [];
    $row = 'flex justify-between gap-3 py-2';
@endphp
<div>
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    <div class="grid grid-cols-2 border-b border-line text-[13px] xl:grid-cols-4 [&>div]:border-line [&>div]:p-4 [&>div:nth-child(-n+2)]:border-b xl:[&>div]:border-b-0 [&>div:nth-child(odd)]:border-r xl:[&>div:not(:last-child)]:border-r">
        <div>
            <p class="text-2xs text-muted"><x-t text="Sağlık (:health_path)"><x-slot:health_path><span class="font-mono">{{ $app->health_path }}</span></x-slot:health_path></x-t></p>
            <div wire:loading.remove wire:target="checkHealth">
                @if ($health === null)
                    <p class="mt-1 font-medium text-muted">{{ __('Bilinmiyor') }}</p>
                @elseif ($health['ok'] ?? false)
                    <p class="mt-1 font-medium text-ok">{{ $health['status'] }} · {{ $health['ms'] }} ms</p>
                @elseif ($app->setup_pending_at)
                    <p class="mt-1 font-medium text-info">{{ __('Kurulum bekleniyor') }}</p>
                    <p class="text-2xs text-muted">{{ ($health['status'] ?? 0) ? 'HTTP '.$health['status'] : ($health['error'] ?? __('Yanıt yok')) }}</p>
                @else
                    <p class="mt-1 font-medium text-crit">{{ ($health['status'] ?? 0) ? $health['status'] : ($health['error'] ?? __('Yanıt yok')) }}</p>
                    @if ($health['location'] ?? null)
                        <p class="text-2xs text-muted">{{ __('Başka bir adrese yönlendiriyor: :location', ['location' => $health['location']]) }}</p>
                    @endif
                @endif
                @if ($health && ($health['url'] ?? null) && parse_url($health['url'], PHP_URL_HOST) !== $app->site->domain)
                    <p class="truncate font-mono text-2xs text-muted" title="{{ $health['url'] }}">{{ $health['url'] }}</p>
                @endif
                @if ($checkedAt)
                    <p class="text-2xs text-muted">{{ __(':time itibarıyla', ['time' => $checkedAt]) }}</p>
                @endif
            </div>
            <p class="mt-1 items-center gap-1.5 font-medium text-muted" wire:loading.flex wire:target="checkHealth"><x-icon name="loader-circle" class="size-3.5 animate-spin" />{{ __('Kontrol ediliyor…') }}</p>
            <button type="button" wire:click="checkHealth" wire:loading.attr="disabled" wire:target="checkHealth" class="text-2xs text-accent hover:underline disabled:opacity-50">{{ __('Şimdi kontrol et') }}</button>
        </div>
        <div>
            <p class="text-2xs text-muted">{{ __('Yayındaki sürüm') }}</p>
            @if ($live)
                <p class="mt-1 font-mono font-medium">{{ '#'.$live->number.($live->shortCommit() ? ' · '.$live->shortCommit() : '') }}</p>
                <span class="text-2xs text-muted">{{ When::withTime($live->finished_at) }}</span>
            @elseif ($app->isManaged())
                <p class="mt-1 font-mono font-medium">releases/{{ $app->current_release ?? '—' }}</p>
            @else
                <p class="mt-1 font-medium">{{ __('Yerinde') }}</p>
                <span class="font-mono text-2xs text-muted">{{ $app->path }}</span>
            @endif
        </div>
        <div>
            <p class="text-2xs text-muted">{{ __('Kuyruk') }}</p>
            @if ($processes === 0)
                <p class="mt-1 font-medium text-muted">{{ __('İşçi yok') }}</p>
            @else
                <p class="mt-1 font-medium">{{ __(':pending bekleyen · :processes işçi', ['pending' => $pending ?? '—', 'processes' => $processes]) }}</p>
            @endif
            @if ($failed)
                <button type="button" wire:click="$parent.show('queues')" class="text-2xs text-crit hover:underline">{{ __(':failed başarısız iş', ['failed' => $failed]) }}</button>
            @elseif ($processes > 0 && $running < $workers->where('processes', '>', 0)->count())
                <span class="text-2xs text-warn">{{ __('Bazı işçiler çalışmıyor') }}</span>
            @endif
        </div>
        <div>
            <p class="text-2xs text-muted">{{ __('Durum') }}</p>
            @if ($maintenance)
                <p class="mt-1 font-medium text-warn">{{ __('Bakım modunda') }}</p>
                <button type="button" wire:click="$parent.show('maintenance')" class="text-2xs text-accent hover:underline">{{ __('Bakım modu') }}</button>
            @else
                <p class="mt-1 font-medium">{{ __('Açık (uygulama)') }}</p>
                <span class="text-2xs text-muted">{{ __('Zamanlayıcı :enabled', ['enabled' => ($schedule['enabled'] ?? false) ? __('açık') : __('kapalı')]) }}@if ($schedule['last_run'] ?? null) {{ __('· son çalışma :last_run', ['last_run' => When::withTime(\Illuminate\Support\Carbon::parse($schedule['last_run']))]) }}@endif</span>
            @endif
        </div>
    </div>
    <div class="grid grid-cols-1 gap-6 p-5 text-[13.5px] lg:grid-cols-2">
        <div>
            <h2 class="mb-2 font-semibold">{{ __('Uygulama bilgileri') }}</h2>
            <dl class="divide-y divide-line text-[13px]">
                <div class="{{ $row }}"><dt class="text-muted">Laravel / PHP</dt><dd>{{ $app->laravel_version ?? '—' }} / {{ $site->php_version }}
                    @if ($fits === true)<span class="text-ok">{{ __('· uyumlu') }}</span>@elseif ($fits === false)<span class="text-crit">{{ __('· uyumsuz') }}</span>@endif</dd></div>
                <div class="{{ $row }}"><dt class="text-muted">{{ __('composer.json PHP isteği') }}</dt><dd class="font-mono">{{ $app->php_requirement ?? '—' }}</dd></div>
                <div class="{{ $row }}"><dt class="text-muted">{{ __('Site kökü') }}</dt><dd class="font-mono">{{ $site->web_root ?? 'public_html' }}</dd></div>
                <div class="{{ $row }}"><dt class="text-muted">{{ __('Uygulama dizini') }}</dt><dd class="truncate font-mono" title="{{ $app->directory() }}">{{ $app->path }}</dd></div>
                @if ($app->isManaged())
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Paylaşılan') }}</dt><dd class="font-mono">storage/, .env</dd></div>
                @endif
                <div class="{{ $row }}"><dt class="text-muted">{{ __('Paket yöneticisi') }}</dt><dd class="font-mono">{{ $app->package_manager ?? '—' }}</dd></div>
            </dl>
        </div>
        <div>
            <h2 class="mb-2 font-semibold">{{ __('Uygulamanın ayarları') }}</h2>
            @if ($about)
                <dl class="divide-y divide-line text-[13px]">
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Ortam') }}</dt><dd class="font-mono">{{ $about['environment'] ?? '—' }}</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Hata ayıklama (APP_DEBUG)') }}</dt>
                        <dd class="{{ ($about['debug'] ?? false) ? 'text-crit' : '' }}">{{ ($about['debug'] ?? false) ? __('Açık, ziyaretçiler hata ayrıntısını görür') : __('Kapalı') }}</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Veritabanı') }}</dt><dd class="font-mono">{{ $about['database'] ?? '—' }}@if ($app->database)
                        · @if (auth()->user()->is_admin || auth()->user()->isCustomer())<a href="{{ route('databases.show', $app->database) }}" wire:navigate class="text-accent hover:underline">{{ $app->database->name }}</a>@else{{ $app->database->name }}@endif
                        @if ($app->database->measured_at)<span class="font-sans text-muted">({{ \App\Support\Bytes::format($app->database->size_bytes) }})</span>@endif @endif</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Önbellek / oturum') }}</dt><dd class="font-mono">{{ $about['cache'] ?? '—' }} / {{ $about['session'] ?? '—' }}</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Kuyruk bağlantısı') }}</dt><dd class="font-mono">{{ $about['queue'] ?? '—' }}</dd></div>
                    @isset($about['mail'])
                        <div class="{{ $row }}"><dt class="text-muted">{{ __('E-posta') }}</dt>
                            <dd class="min-w-0 text-right"><span class="font-mono">{{ ($about['mail']['mailer'] ?? '') ?: '—' }}</span>@if ($about['mail']['from'] ?? '') <span class="font-mono text-muted">· {{ $about['mail']['from'] }}</span>@endif
                                @if ($mailProblems)
                                    <span class="block text-warn">{{ __('Bu sunucudan gönderemiyor') }}@if ($canFixMail) · <button type="button" wire:click="$parent.show('environment')" class="text-accent hover:underline">{{ __('Ayarla') }}</button>@endif</span>
                                @endif
                            </dd></div>
                    @endisset
                </dl>
                <button type="button" wire:click="$parent.show('environment')" class="mt-2 text-[13px] text-accent hover:underline">{{ __('.env dosyasını düzenle') }}</button>
            @else
                <p class="text-[13px] text-muted"><x-t text="Uygulama şu an ayarlarını bildiremedi. Hatayı görmek için :logs bakın."><x-slot:logs><button type="button" wire:click="$parent.show('logs')" class="text-accent hover:underline">{{ __('günlüklere') }}</button></x-slot:logs></x-t></p>
            @endif
        </div>
    </div>
</div>
