<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name), and the
    // jobs those senders read from, without which they run and send nothing (EA-2, E-01/E-02). Each entry is held to
    // this by Tests\Feature\EssentialCronTest.
    'essential' => [
        'library:digest',            // emails the library digest
        'library:scan',              // writes the alerts the digest sends; without it every digest is empty
        'intelligence:collect',      // gathers what library:scan reads; bounded passes that stop in time for the worker
        'analytics:briefings',       // ExecutiveBriefingReady (database + mail)
        'analytics:run-engines',     // CriticalAlertTriggered from critical insights
        'analytics:compute-metrics', // CriticalAlertTriggered from metric anomalies
    ],

    // Paused on purpose while essential_only is on: they send nothing. Listed so the owner can decide each one.
    //   intelligence:prune               retention (visitor hashes 8 days, questions 90): POPIA s14, owner decision
    //   analytics:recompute-dna          nightly recompute; also runs after metrics are computed
    //   analytics:run-scheduled-reports  writes report history only; the panel says it is paused
];
