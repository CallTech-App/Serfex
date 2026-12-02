@php
    use App\Services\Laravel\SetupLinks;
    use App\Support\When;
    $waiting = $app?->setup_pending_at !== null;
    $button = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
@endphp
<div @class(['hidden' => $app === null])>
    @if ($app !== null)
        {{-- The page notices by itself when the setup is finished. --}}
        @if ($waiting)
            <div wire:poll.30s hidden></div>
        @endif
        <div class="relative overflow-hidden rounded-xl border border-line bg-surface py-3.5 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-info"></span>
            <div class="flex items-start gap-3">
                <x-icon name="{{ $waiting ? 'clock' : 'link' }}" class="mt-0.5 text-info" />
                <div class="min-w-0 flex-1">
                    <p class="font-medium">{{ $waiting ? __('Kurulum bekleniyor') : __('Kurulum bağlantısı') }}</p>
                    <p class="mt-0.5 max-w-3xl text-[13px] text-muted">
                        @if ($waiting && $link)
                            {{ __('Uygulama kuruldu; son adım tarayıcıda tamamlanır. Bağlantıyı açan kişi kurulumu bitirir, bu yüzden yalnızca sitenin sahibiyle paylaşın. Uygulama yanıt vermeye başlayınca bağlantı silinir.') }}
                        @elseif ($waiting)
                            {{ __('Uygulama kuruldu; son adım tarayıcıda tamamlanır. Kurulum komutu bir bağlantı yazmadı ya da bağlantı silindi: sitenin adresini açarak tamamlayın. Uygulama yanıt vermeye başlayınca bu uyarı kalkar.') }}
                        @else
                            {{ __('Uygulama yanıt veriyor. Kurulumu tarayıcıda tamamlamak için bağlantı bir süre daha burada durur; işiniz bittiyse silin.') }}
                        @endif
                    </p>
                    <div class="mt-3 flex flex-wrap items-center gap-2" x-data="{ copied: false }">
                        @if ($link)
                            <a href="{{ $link }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"
                               class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110"><x-icon name="external-link" />{{ __('Kurulumu tamamla') }}</a>
                            <button type="button" @click="navigator.clipboard.writeText(@js($link)); copied = true; setTimeout(() => copied = false, 2000)" class="{{ $button }}">
                                <x-icon name="copy" /><span x-show="! copied">{{ __('Bağlantıyı kopyala') }}</span><span x-show="copied" x-cloak>{{ __('Kopyalandı') }}</span>
                            </button>
                            @if ($recipients !== [])
                                <button type="button" wire:click="send" wire:loading.attr="disabled" wire:target="send"
                                        wire:confirm="{{ __('Kurulum bağlantısı :to adresine e-postayla gönderilsin mi?', ['to' => implode(', ', $recipients)]) }}"
                                        title="{{ implode(', ', $recipients) }}" class="{{ $button }}">
                                    <x-icon name="send" />{{ __('Müşteriye e-postayla gönder') }}
                                </button>
                            @endif
                            <button type="button" wire:click="forget" class="flex h-9 items-center rounded-md px-2.5 text-[13.5px] text-muted hover:bg-surface-2 hover:text-fg">{{ __('Bağlantıyı sil') }}</button>
                        @else
                            <a href="{{ ($app->site->hasHttps() ? 'https://' : 'http://').$app->site->primaryHost() }}" target="_blank" rel="noopener noreferrer" class="{{ $button }}"><x-icon name="external-link" />{{ __('Siteyi aç') }}</a>
                        @endif
                    </div>
                    @if ($sendError)
                        <p class="mt-2 text-[13px] text-crit">{{ __('Bağlantı gönderilemedi: :reason', ['reason' => $sendError]) }}</p>
                    @endif
                    @if ($link)
                        <p class="mt-2.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-2xs text-muted">
                            <span class="font-mono text-fg">{{ SetupLinks::masked($link) }}</span>
                            <span>· {{ __(':date tarihinde silinir', ['date' => When::date($app->setup_link_at->copy()->addDays($waiting ? SetupLinks::WAITING_DAYS : SetupLinks::ANSWERING_DAYS))]) }}</span>
                            @if ($app->setup_link_sent_at)
                                <span>· {{ __('Müşteriye gönderildi: :time', ['time' => When::withTime($app->setup_link_sent_at)]) }}</span>
                            @endif
                            @if ($recipients !== [])
                                <span>· {{ __('Müşteri bu düğmeyi kendi panelinde de görür. E-posta :to adresine gider.', ['to' => implode(', ', $recipients)]) }}</span>
                            @endif
                        </p>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
