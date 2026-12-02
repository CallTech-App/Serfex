<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\LaravelApp;
use App\Services\Laravel\SetupLinks;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Kurulum bekleniyor", on the application's page and on its site's: the
 * button that opens the address an application printed for finishing its
 * setup in a browser. Whoever may see the site sees it: administrators
 * and the customer who owns it, with or without the Laravel toolkit in
 * their package (which is why this is a site component). Only an
 * administrator mails it.
 */
#[ForCustomers(except: ['send'])]
class SetupLink extends Component
{
    #[Locked]
    public int $appId;

    /** Why the link could not be mailed. */
    public ?string $sendError = null;

    public function mount(int $appId): void
    {
        $this->appId = $appId;
    }

    /**
     * Mails the link to the customer who owns the site.
     */
    public function send(SetupLinks $links): void
    {
        $app = $this->app();
        if ($app === null || ! auth()->user()->is_admin) {
            return;
        }
        $this->sendError = $links->send($app);
        if ($this->sendError === null) {
            $this->dispatch('toast', message: __('Bağlantı :to adresine gönderildi.', ['to' => implode(', ', $links->recipients($app))]));
        }
    }

    public function forget(SetupLinks $links): void
    {
        $app = $this->app();
        $token = $app === null ? null : $links->forget($app);
        if ($token === null) {
            return;
        }
        $this->sendError = null;
        $this->dispatch('toast', message: __('Kurulum bağlantısı silindi.'), source: $this->getId(), undo: ['method' => 'restore', 'args' => [$token]]);
    }

    public function restore(string $token, SetupLinks $links): void
    {
        $app = $this->app();
        if ($app !== null && $links->restore($app, $token)) {
            $this->dispatch('toast', message: __('Kurulum bağlantısı geri getirildi.'));
        }
    }

    /**
     * The application, for somebody who may see its site.
     */
    private function app(): ?LaravelApp
    {
        $app = LaravelApp::with('site.systemUser.customer', 'template')->find($this->appId);

        return $app?->site !== null && auth()->user()->canSeeSite($app->site) ? $app : null;
    }

    public function render(SetupLinks $links): View
    {
        $app = $this->app();
        $link = $app === null ? null : SetupLinks::current($app);
        $shown = $app !== null && ($link !== null || $app->setup_pending_at !== null);

        return view('livewire.sites.setup-link', [
            'app' => $shown ? $app : null,
            'link' => $link,
            'recipients' => $shown && auth()->user()->is_admin ? $links->recipients($app) : [],
        ]);
    }
}
