<?php

namespace App\Http\Controllers;

use App\Services\Pusher\PusherBroadcastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PusherAuthController extends Controller
{
    /**
     * Authorize private Pusher channel subscriptions for the authenticated user.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'socket_id'    => ['required', 'string', 'regex:/^\d+\.\d+$/'],
            'channel_name' => ['required', 'string', 'max:200'],
        ]);

        $channelName = $validated['channel_name'];

        if (!preg_match('/^private-user-(\d+)$/', $channelName, $matches) || (int) $matches[1] !== (int) $request->user()->id) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $authPayload = PusherBroadcastService::authorizePrivateChannel(
            $validated['socket_id'],
            $channelName
        );

        if ($authPayload === null) {
            return response()->json(['message' => 'Pusher is not configured.'], 503);
        }

        return response()->json($authPayload);
    }
}
