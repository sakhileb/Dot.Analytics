<?php

// EA-4 (D-11, P-04): how long each table that only ever grew is kept. A value is days; 0 means "keep for ever". The
// prune command (`analytics:prune`) reads these. Business data (snapshots, computed metrics) is kept long on purpose.
return [
    'report_runs_days' => (int) env('RETAIN_REPORT_RUNS_DAYS', 365),
    'engine_runs_days' => (int) env('RETAIN_ENGINE_RUNS_DAYS', 180),
    'ai_usage_days' => (int) env('RETAIN_AI_USAGE_DAYS', 730),
    'resolved_alerts_days' => (int) env('RETAIN_RESOLVED_ALERTS_DAYS', 365),
    'invitations_days' => (int) env('RETAIN_INVITATIONS_DAYS', 60),
    'read_notifications_days' => (int) env('RETAIN_READ_NOTIFICATIONS_DAYS', 90),
    'unread_notifications_days' => (int) env('RETAIN_UNREAD_NOTIFICATIONS_DAYS', 365),
    'failed_jobs_days' => (int) env('RETAIN_FAILED_JOBS_DAYS', 30),
    'audit_days' => (int) env('RETAIN_AUDIT_DAYS', 730),
    // The address and browser on an audit row are personal data and are cleared long before the row itself goes (D-08).
    'audit_ip_days' => (int) env('RETAIN_AUDIT_IP_DAYS', 90),
    'snapshots_days' => (int) env('RETAIN_SNAPSHOTS_DAYS', 1095),
    'metrics_days' => (int) env('RETAIN_METRICS_DAYS', 1095),
];
