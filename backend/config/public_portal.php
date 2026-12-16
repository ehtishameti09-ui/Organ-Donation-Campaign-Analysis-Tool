<?php

/**
 * Module 12 — Public Campaign Analysis & Awareness Portal.
 *
 * Everything the portal publishes is a combined total for the whole network.
 * No hospital, patient or donor is ever named, and no figure is published for a
 * group of fewer than `min_cell` people, so nobody can work out who a patient
 * is from what the portal shows.
 *
 * How the hiding works (see App\Services\PublicStatistics):
 *  - a count of 1 to min_cell-1 people is replaced by "fewer than {min_cell}";
 *  - a rate is only published when at least min_cell people are behind it;
 *  - in a breakdown (by organ, by quarter...), if only one cell would be
 *    hidden, a second one is hidden as well. Otherwise the hidden cell could be
 *    worked out by subtracting the others from the total.
 */
return [

    /*
     | The smallest group a figure may describe. 10 rather than the common 5
     | because the network is small (a handful of hospitals, few heart and lung
     | transplants), so small totals say more about the people behind them than
     | they would in a national registry. Raising it hides more figures;
     | lowering it below 5 is not recommended.
     */
    'min_cell' => 10,

    /* How long the published figures are cached. Recording a follow-up clears it. */
    'cache_seconds' => 600,

    /* Quarters shown on the transplant and waiting-list trend charts. */
    'trend_quarters' => 8,

    /* The look-back window of the fairness summary. */
    'fairness_window_months' => 12,
];
