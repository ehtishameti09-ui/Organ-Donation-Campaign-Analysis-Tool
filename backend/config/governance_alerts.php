<?php

/**
 * Module 11 — Governance alerts.
 *
 * Each rule watches one thing the system already records and raises an alert
 * when it crosses a threshold. The values below are only DEFAULTS.
 *
 * Who sets the limits (`scope`):
 *  - 'hospital': clinical rules. Each hospital account sets its own values for
 *    its own hospital only; a change never affects another hospital. Linked
 *    staff and auditors can read them, the super admin can read them, nobody
 *    else can change them. A hospital with no stored value uses the default.
 *  - 'network': the security rule (failed sign-ins). One value for the whole
 *    site, set by the super admin, who also acknowledges its alerts.
 * Every change needs a written reason and goes to the immutable audit trail.
 *
 * `min` / `max` are HARD limits: a hospital can always make a rule stricter,
 * but can only loosen it as far as `max` (or `min` for minimum-count settings).
 * `can_disable` false means the rule cannot be switched off at all, because it
 * guards patient safety or the site's security.
 *
 * Rules are fixed in code (what is measured, how it is defined); thresholds are
 * data (how much is too much).
 *
 * Param types:
 *  - number:  min / max bound what the settings screen accepts; `integer` true
 *             means whole numbers only.
 *  - select:  one of `options` (key => label).
 * Every rule also has an implicit boolean `enabled` setting (default true).
 *
 * Kept in its own file, like config/outcomes.php, so Module 11 can change
 * without touching the configuration Modules 7-10 depend on.
 */
return [

    /*
     | The dashboard re-evaluates when its last evaluation is older than this.
     | The scheduled `governance:evaluate` sweep runs every five minutes so
     | alerts are raised even when nobody has the page open. A dashboard that is
     | at most a minute stale is the agreed replacement for "real-time": live
     | push would be extra machinery for no clinical benefit at these timescales.
     */
    'refresh_seconds' => 60,

    /* An acknowledgement must say what was done about the alert. */
    'acknowledge_note_min' => 10,

    /* Every threshold change must say why. */
    'change_reason_min' => 10,

    'rules' => [

        'override_rate' => [
            'label'       => 'Override rate above threshold',
            'short'       => 'Override rate',
            'severity'    => 'warning',
            'scope'       => 'hospital',
            'can_disable' => true,
            'source'      => 'Allocation decisions (Module 5)',
            'description' => 'Share of a hospital\'s confirmed allocation decisions that did not take the top-ranked candidate. Rejections are excluded: they are a refusal, not a choice of someone else.',
            'params' => [
                'threshold_pct' => ['label' => 'Alert when overrides exceed', 'type' => 'number', 'unit' => '%',        'default' => 25, 'min' => 1, 'max' => 50,  'integer' => false],
                'window_days'   => ['label' => 'Look-back window',            'type' => 'number', 'unit' => 'days',     'default' => 90, 'min' => 30, 'max' => 365, 'integer' => true],
                'min_decisions' => ['label' => 'Minimum decisions to judge',  'type' => 'number', 'unit' => 'decisions', 'default' => 5, 'min' => 1, 'max' => 50,  'integer' => true],
            ],
        ],

        'survival_below_baseline' => [
            'label'       => 'Hospital survival below baseline',
            'short'       => 'Survival vs baseline',
            'severity'    => 'critical',
            'scope'       => 'hospital',
            'can_disable' => false,
            'source'      => 'Post-transplant follow-ups (Module 10)',
            'description' => 'A transplant centre\'s patient survival at the chosen checkpoint, against the combined survival of every OTHER centre. Other centres rather than the whole network, so a large under-performing centre cannot drag the baseline down to meet itself. The baseline is the same for every hospital; each hospital only sets how far below it is acceptable.',
            'params' => [
                'margin_pp' => ['label' => 'Alert when below baseline by more than', 'type' => 'number', 'unit' => 'percentage points', 'default' => 10, 'min' => 1, 'max' => 20, 'integer' => false],
                'horizon'   => ['label' => 'Survival checkpoint',                    'type' => 'select', 'default' => '1y', 'options' => ['30d' => '30 days', '6m' => '6 months', '1y' => '1 year']],
                'min_known' => ['label' => 'Minimum known outcomes to judge',        'type' => 'number', 'unit' => 'transplants', 'default' => 10, 'min' => 3, 'max' => 50, 'integer' => true],
            ],
        ],

        'age_deviation' => [
            'label'       => 'Recipient age deviation',
            'short'       => 'Age deviation',
            'severity'    => 'warning',
            'scope'       => 'hospital',
            'can_disable' => true,
            'source'      => 'Allocation runs and decisions (Modules 4-5)',
            'description' => 'Average age of the recipients a hospital chose, against the average age of the waitlist each organ was offered to (the eligible candidate pool recorded with the decision). Compared per decision, because a heart waitlist and a kidney waitlist have different ages.',
            'params' => [
                'max_years'     => ['label' => 'Alert when the averages differ by more than', 'type' => 'number', 'unit' => 'years',     'default' => 10,  'min' => 1,  'max' => 20,  'integer' => false],
                'window_days'   => ['label' => 'Look-back window',                            'type' => 'number', 'unit' => 'days',      'default' => 180, 'min' => 30, 'max' => 365, 'integer' => true],
                'min_decisions' => ['label' => 'Minimum decisions to judge',                  'type' => 'number', 'unit' => 'decisions', 'default' => 5,   'min' => 1,  'max' => 50,  'integer' => true],
            ],
        ],

        'failed_logins' => [
            'label'       => 'Repeated failed sign-ins',
            'short'       => 'Failed sign-ins',
            'severity'    => 'critical',
            'scope'       => 'network',
            'can_disable' => false,
            'source'      => 'Sign-in audit trail',
            'description' => 'Wrong-password attempts against one account within a short window. The alert stays open while attempts continue and clears after a quiet window with none.',
            'params' => [
                'attempts'       => ['label' => 'Alert at this many failed attempts', 'type' => 'number', 'unit' => 'attempts', 'default' => 5,  'min' => 2, 'max' => 20,   'integer' => true],
                'window_minutes' => ['label' => 'Within',                             'type' => 'number', 'unit' => 'minutes',  'default' => 15, 'min' => 5, 'max' => 1440, 'integer' => true],
            ],
        ],

        'pending_approvals' => [
            'label'       => 'Approvals waiting too long',
            'short'       => 'Pending approvals',
            'severity'    => 'warning',
            'scope'       => 'hospital',
            'can_disable' => false,
            'source'      => 'Approval board (Module 7)',
            'description' => 'Approval cases still open after the limit. Each case counts against the hospital whose action it is waiting on: the receiving hospital while an offer is unanswered, otherwise the procuring hospital.',
            'params' => [
                'max_hours' => ['label' => 'A case is overdue after',   'type' => 'number', 'unit' => 'hours', 'default' => 24, 'min' => 1, 'max' => 72, 'integer' => true],
                'min_cases' => ['label' => 'Alert at this many overdue', 'type' => 'number', 'unit' => 'cases', 'default' => 1,  'min' => 1, 'max' => 10, 'integer' => true],
            ],
        ],
    ],
];
