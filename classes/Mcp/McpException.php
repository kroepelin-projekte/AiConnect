<?php

declare(strict_types=1);

namespace AiConnect\Mcp;

/**
 * Anything that went wrong while talking to an MCP server.
 *
 * One exception type for the whole package on purpose. Every caller does the same thing with it -
 * the administration shows it next to the server it belongs to, a tool call turns it into a
 * sentence the model can read - and none of them branches on which layer it came from, so
 * distinguishing a connection failure from a protocol error would only make the catching longer.
 * The original throwable is kept as the previous exception for the log.
 */
final class McpException extends \RuntimeException {}
