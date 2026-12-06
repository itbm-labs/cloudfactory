<?php

namespace App\Services\Secrets;

/**
 * The panel could not read a secret from a secret manager. The message is for the customer: it
 * names the account, the path and the key, and never has a value or a credential.
 */
class SecretUnavailable extends \RuntimeException {}
