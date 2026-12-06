<?php

namespace App\Services\Notifications\Channels;

use RuntimeException;

/**
 * A channel did not accept a message. The message of the exception is safe to show to people:
 * it has no address path and no token.
 */
class ChannelFailed extends RuntimeException {}
