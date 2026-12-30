<?php

/*
|--------------------------------------------------------------------------
| TYBUEL FLOW — Dynamic Service Occupancy (FLOW-01)
|--------------------------------------------------------------------------
|
| Central configuration for the derived occupancy safeguards. These values
| are operational policy only: they are never persisted as an expected
| finish and never represent a guaranteed release time.
|
*/

return [

    /*
    | Bounded uncertainty window (minutes) applied while an active service
    | session has passed its expected finish (overtime). Until the session
    | actually completes or is terminated early, the professional is treated
    | as occupied for at most this many minutes beyond "now". The window
    | rolls forward with time and is re-evaluated live by both the slot
    | availability computation and the final booking conflict validation.
    */
    'overtime_uncertainty_window_minutes' => (int) env('FLOW_OVERTIME_WINDOW_MINUTES', 60),

];
