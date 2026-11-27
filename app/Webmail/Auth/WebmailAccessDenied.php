<?php

namespace App\Webmail\Auth;

use RuntimeException;

/** The mailbox password was right, but the admin has not granted webmail access. */
class WebmailAccessDenied extends RuntimeException {}
