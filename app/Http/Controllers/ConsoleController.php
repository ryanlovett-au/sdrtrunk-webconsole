<?php

namespace App\Http\Controllers;

use App\Actions\Console\BuildDefaultLayout;
use App\Models\User;
use App\Relay\ConsoleTickets;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

class ConsoleController extends Controller
{
    public function show(BuildDefaultLayout $layout): View
    {
        return view('console', [
            'config' => [
                'layout' => $layout->build(),
                'layoutUrl' => route('console.layout', absolute: false),
                'ticketUrl' => route('console.ticket', absolute: false),
                'relayUrl' => config('relay.public_url'),
            ],
        ]);
    }

    /**
     * The layout again, after the talkgroups changed.
     */
    public function layout(BuildDefaultLayout $layout): JsonResponse
    {
        return response()->json($layout->build());
    }

    /**
     * A ticket to connect to the relay with.
     */
    public function ticket(#[CurrentUser] User $user, ConsoleTickets $tickets): JsonResponse
    {
        return response()->json(['ticket' => $tickets->issue($user)]);
    }
}
