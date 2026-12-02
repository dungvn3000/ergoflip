<?php

namespace App\Libraries;

/** The player's boxes cannot pay bet + fee. Its own class so callers branch on the type, not on the message text. */
class NotEnoughErg extends PublicError
{
    public function __construct()
    {
        parent::__construct('not enough ERG in your wallet for this bet + fee');
    }
}
