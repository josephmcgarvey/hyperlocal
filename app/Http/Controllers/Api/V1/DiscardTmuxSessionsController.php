<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class DiscardTmuxSessionsController extends Controller
{
    /**
     * Accept and discard a tmux session report.
     *
     * tmux reporting has been removed, but agents released before that still
     * post a session list on every poll. Answering 404 would have each of them
     * log an error once a minute until it is upgraded, so the route stays and
     * does nothing. Remove it once no device reports a version older than the
     * one that stopped sending.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => []]);
    }
}
