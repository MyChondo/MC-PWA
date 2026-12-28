<?php

namespace Espo\Modules\McPwa\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;

/**
 * Answers 200 only for a request with a valid session; without one the core answers 401.
 * The service worker asks it before it shows a push message: without a session the message
 * is shown without its text.
 * GET /api/v1/McPwa/session
 */
class GetSession implements Action
{
    public function process(Request $request): Response
    {
        return ResponseComposer::json(['success' => true]);
    }
}
