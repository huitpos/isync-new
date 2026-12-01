<?php

// ERP and receiving settings for the POS server (CL-031).
return [
    // A delivery cost more than this fraction above the cost the current prices are based on is treated
    // as a possible encoding mistake: approval stops and asks the user to confirm. 0.30 = 30%.
    'unusual_cost_increase' => env('ERP_UNUSUAL_COST_INCREASE', 0.30),
    // CL-042: a Z is sent to ERP only after it and its parts have been quiet this many minutes
    'z_settle_minutes' => 10,
];
