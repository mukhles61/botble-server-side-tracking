<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

class FrontendScriptRenderer
{
    public function __construct(protected TrackingSettings $settings, protected PageEvents $pageEvents)
    {
    }

    public function render(): string
    {
        if (! $this->settings->bool('enabled') || ! $this->settings->bool('browser_inject_events')) {
            return '';
        }

        $pixelId = e((string) $this->settings->get('meta_pixel_id'));
        $endpoint = e(route('botble-server-side-tracking.event'));
        $injectPixel = $this->settings->bool('meta_enabled') && $this->settings->bool('browser_inject_pixel_base') && $pixelId;
        $manageMeta = $this->settings->bool('browser_plugin_manage_meta');
        $sendServerCopy = $this->settings->bool('browser_send_server_copy');
        $addEventId = $this->settings->bool('browser_add_event_id');
        $currency = (string) (get_application_currency()?->title ?? '');
        $pageEvents = $this->pageEvents->forScript();

        return view('plugins/botble-server-side-tracking::frontend.script', compact(
            'pixelId',
            'endpoint',
            'injectPixel',
            'manageMeta',
            'sendServerCopy',
            'addEventId',
            'currency',
            'pageEvents'
        ))->render();
    }
}
