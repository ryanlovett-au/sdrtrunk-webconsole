<?php

namespace App\Http\Controllers;

use App\Actions\Console\BuildLayout;
use App\Models\User;
use App\Relay\ConsoleTickets;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

class ConsoleController extends Controller
{
    public function show(#[CurrentUser] User $user, BuildLayout $layout): View
    {
        return view('console.index', [
            'config' => [
                'layout' => $layout->build($user),
                'layoutUrl' => route('console.layout', absolute: false),
                'layoutsUrl' => route('console.layouts.store', absolute: false),
                'settingsUrl' => route('console.settings', absolute: false),
                'talkgroupsUrl' => route('console.talkgroups', absolute: false),
                'ticketUrl' => route('console.ticket', absolute: false),
                'relayUrl' => config('relay.public_url'),
            ],
        ]);
    }

    /**
     * A ticket to connect to the relay with.
     */
    public function ticket(#[CurrentUser] User $user, ConsoleTickets $tickets): JsonResponse
    {
        return response()->json(['ticket' => $tickets->issue($user)]);
    }
}
