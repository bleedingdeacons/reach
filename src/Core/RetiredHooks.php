<?php

declare(strict_types=1);

namespace Reach\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Scheduled events Reach no longer has, kept by name so that one an earlier
 * version left behind can be cleared.
 *
 * On their own because deactivating has to clear them whether or not Unity is
 * there, and Plugin cannot be loaded without it.
 */
final class RetiredHooks
{
    /**
     * Purged call requests past a retention window. They are now durable
     * history with no caller PII.
     */
    public const PURGE_CALL_REQUESTS = 'reach_purge_call_requests';

    /**
     * Swept expired alerts for Hand, the handset app whose server side moved
     * to Sentinel's Monitor module.
     */
    public const PURGE_ALERTS = 'reach_purge_alerts';
}
