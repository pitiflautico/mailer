<?php

namespace App\Webmail\Contracts;

/**
 * Marker for drivers only administrators may use (e.g. master-user access to
 * this server's mailboxes). Enforced by MailConnector on every connection.
 */
interface RequiresAdmin {}
