<?php

declare(strict_types=1);

namespace AiConnect\Platform\Catalog;

use Exception;

/**
 * The platform's model list could not be read. The message is shown to the administrator, so it
 * names the HTTP status or the shape problem and never the request headers - the key is in them.
 */
final class ModelListingException extends Exception {}
