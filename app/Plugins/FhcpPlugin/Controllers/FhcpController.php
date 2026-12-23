<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Controllers;

use App\Controllers\Secure_Controller;
use App\Plugins\FhcpPlugin\FhcpPlugin;
use App\Plugins\FhcpPlugin\Models\SaleSync;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * The plugin's own page: find a patient to start a sale for, and see which
 * sales have reached the clinic system and which are still waiting.
 *
 * Guarded by the 'fhcp' permission registered in FhcpPlugin::install().
 */
class FhcpController extends Secure_Controller
{
    use PluginControllerTrait;

    /**
     * One "retry now" works through at most this many sales.
     */
    private const RETRY_BATCH = 50;

    private readonly FhcpPlugin $plugin;

    public function __construct()
    {
        parent::__construct('fhcp');

        $this->plugin = $this->enabledPlugin();
    }

    public function getIndex(): string
    {
        $queue = new SaleSync();

        return $this->plugin->renderPluginView('patients', [
            'configured' => $this->plugin->client()->isConfigured(),
            'counts'     => $queue->counts(),
            'entries'    => $queue->recent(),
        ]);
    }

    /**
     * Tries every unsent sale again now, including ones the clinic refused —
     * for after the cause has been fixed. A person asked, so this goes ahead
     * even while automatic sending is paused after an outage.
     */
    public function postRetry(): ResponseInterface
    {
        $queue = new SaleSync();
        $queue->requeueUnsent();

        $result  = $this->plugin->syncService()->flush(self::RETRY_BATCH);
        $counts  = $queue->counts();
        $waiting = $counts[SaleSync::PENDING] + $counts[SaleSync::FAILED];

        return $this->response->setJSON([
            'success' => $waiting === 0,
            'message' => $waiting === 0
                ? lang('FhcpPlugin.retry_all_sent', [$result['sent']])
                : lang('FhcpPlugin.retry_some_waiting', [$result['sent'], $waiting]),
        ]);
    }
}
