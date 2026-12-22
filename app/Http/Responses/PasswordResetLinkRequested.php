<?php

namespace App\Http\Responses;

use Illuminate\Contracts\Auth\PasswordBroker;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

/**
 * The answer when no reset link was sent. It is the same as when one was, so that it doesn't tell who has an account.
 */
class PasswordResetLinkRequested extends SuccessfulPasswordResetLinkRequestResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct()
    {
        parent::__construct(PasswordBroker::RESET_LINK_SENT);
    }
}
