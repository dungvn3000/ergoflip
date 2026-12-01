<?php

namespace App\Libraries;

/**
 * An error whose message is written for players and is safe to show them. Any other RuntimeException is logged in
 * full and answered with a generic message (Game::api): it may carry node output, server paths or config details.
 */
class PublicError extends \RuntimeException
{
}
