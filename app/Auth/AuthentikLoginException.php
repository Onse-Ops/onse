<?php

namespace App\Auth;

use RuntimeException;

/**
 * A refused SSO login. The message is safe to show on the login page.
 */
final class AuthentikLoginException extends RuntimeException {}
