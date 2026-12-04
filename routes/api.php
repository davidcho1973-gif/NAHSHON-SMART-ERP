<?php

use Illuminate\Support\Facades\Route;

// Note: Universal scanner and compatibility shim requests have been moved to routes/web.php
// under the /smart-company-api/ prefix to ensure session cookies are not stripped by CDNs/load balancers.


// Slack button presses. Stateless (no session/CSRF): the request is trusted only through
// Slack's signature, and the presser's ERP permissions are re-checked on every action.
Route::post('/slack/interactions', \App\Http\Controllers\SlackInteractionController::class)
    ->middleware(\App\Http\Middleware\VerifySlackSignature::class)
    ->name('slack.interactions');
