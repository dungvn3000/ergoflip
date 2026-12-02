<?php

namespace App\Libraries;

/**
 * A request the player got wrong (bad address, bet out of range...): its message is safe to show, answered with 400.
 * Library InvalidArgumentExceptions are not this: they may be config errors (Game::api logs them, shows nothing).
 */
class BadRequest extends PublicError
{
}
