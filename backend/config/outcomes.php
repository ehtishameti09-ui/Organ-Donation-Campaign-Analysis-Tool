<?php

/**
 * Module 10 — Post-Transplant Outcome Analytics.
 *
 * Kept in its own file rather than config/governance.php so the outcome rules
 * can change without touching the configuration Modules 7-9 depend on.
 */
return [

    /*
     | Follow-up checkpoints, in days after the transplant. These are the
     | conventional reporting horizons used by transplant registries: early
     | (30-day) outcome reflects surgery and the first rejection window, 6 months
     | the infection-heavy period, and 1 year is the headline survival figure.
     |
     | Keys are what is stored in transplant_follow_ups.milestone, so renaming one
     | orphans existing rows. Add new ones freely.
     */
    'milestones' => [
        '30d' => ['days' => 30,  'label' => '30 days'],
        '6m'  => ['days' => 182, 'label' => '6 months'],
        '1y'  => ['days' => 365, 'label' => '1 year'],
    ],

    /*
     | A follow-up may be recorded this many days BEFORE its checkpoint (the
     | clinic visit rarely lands on the exact day), and is reported as overdue
     | this many days AFTER it.
     */
    'early_window_days'   => 14,
    'overdue_after_days'  => 30,

    /*
     | The complication vocabulary. A fixed list rather than free text, because
     | Risk Trend Analysis (10.2) has to count them: "infection", "Infection" and
     | "post-op infection" typed by three people would be three categories.
     */
    'complications' => [
        'acute_rejection'         => 'Acute rejection',
        'chronic_rejection'       => 'Chronic rejection',
        'infection'               => 'Infection',
        'delayed_graft_function'  => 'Delayed graft function',
        'vascular_thrombosis'     => 'Vascular thrombosis',
        'surgical'                => 'Surgical complication (bleeding, leak, wound)',
        'other'                   => 'Other',
    ],

    /*
     | Below this many transplants with a known outcome, a rate is reported with
     | an explicit "too few to conclude" warning instead of being presented as a
     | finding. Correlation needs more than a rate does.
     */
    'min_sample_rate'        => 5,
    'min_sample_correlation' => 30,

    /*
     | Urgency bands (urgency_score is 1-10) and ischemia bands (fraction of the
     | organ's own cold-ischemia limit - raw minutes cannot be compared across
     | organ types, since 6 hours is routine for a kidney and fatal for a heart).
     */
    'urgency_bands' => [
        ['key' => 'low',      'label' => 'Low (1–3.9)',      'min' => 0,   'max' => 4],
        ['key' => 'moderate', 'label' => 'Moderate (4–6.9)', 'min' => 4,   'max' => 7],
        ['key' => 'high',     'label' => 'High (7–8.9)',     'min' => 7,   'max' => 9],
        ['key' => 'critical', 'label' => 'Critical (9–10)',  'min' => 9,   'max' => null],
    ],

    'ischemia_bands' => [
        ['key' => 'short',    'label' => 'Under 50% of limit', 'min' => 0,    'max' => 0.5],
        ['key' => 'moderate', 'label' => '50–75% of limit',    'min' => 0.5,  'max' => 0.75],
        ['key' => 'long',     'label' => '75–100% of limit',   'min' => 0.75, 'max' => 1.0],
        // max null = no upper bound (INF would not survive json_encode).
        ['key' => 'breached', 'label' => 'Over the limit',     'min' => 1.0,  'max' => null],
    ],
];
