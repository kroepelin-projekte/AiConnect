<?php

declare(strict_types=1);

namespace AiConnect\Mcp;

use GuzzleHttp\Psr7\HttpFactory as GuzzleFactory;
use ilSetting;
use Mcp\Client;
use Mcp\Client\Transport\HttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory as NyholmFactory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Builds a connected MCP client for one configured server.
 *
 * Two things in here are decisions rather than plumbing.
 *
 * **The timeouts are not the SDK's.** `Mcp\Client\Builder` defaults to 30 seconds for the
 * handshake and 120 for a request, which is a sensible default for a command-line client and a
 * disaster in a web request: a server that has gone away would hold a chat request open for two
 * minutes with nothing to show for it. The plugin's own `mcp_timeout` setting - 15 seconds unless
 * an administration raises it - applies to both.
 *
 * **The PSR-17 factories are named, not discovered.** `HttpTransport` and `Psr18Client` both fall
 * back to `php-http/discovery`, and discovery in this plugin's vendor directory finds a wrapper
 * with no implementation behind it and fails with "No PSR-17 request factory found" - a message
 * that says nothing about MCP. ILIAS itself ships both `nyholm/psr7` and `guzzlehttp/psr7`, so the
 * factory is picked from those two by name and the failure, if ILIAS ever ships neither, says what
 * is actually missing.
 */
final class McpConnection
{
    public const string SETTING_TIMEOUT = 'mcp_timeout';
    public const int TIMEOUT_FALLBACK = 15;

    /**
     * What this client calls itself in the MCP handshake. Deliberately the version of *this
     * client implementation* and not the plugin's: a server that logs it or branches on it cares
     * which client it is talking to, and bumping it with every plugin release would tell it that
     * something changed when nothing did.
     */
    private const string CLIENT_NAME = 'kpg-ai-connect';
    private const string CLIENT_VERSION = '1.0.0';

    public function __construct(
        private readonly ilSetting $settings,
    ) {}

    public function timeoutSeconds(): int
    {
        $configured = (int) $this->settings->get(self::SETTING_TIMEOUT, (string) self::TIMEOUT_FALLBACK);

        // A timeout of zero is "wait forever" in every layer below this one, which is the one
        // answer a web request cannot live with.
        return $configured > 0 ? $configured : self::TIMEOUT_FALLBACK;
    }

    /**
     * A client that has completed the MCP handshake with this server.
     *
     * @throws McpException when the server cannot be reached, refuses the handshake or is not
     *                      configured with an endpoint
     */
    public function connect(arMcpServer $server): Client
    {
        $endpoint = trim($server->getEndpoint());

        if ($endpoint === '') {
            throw new McpException(sprintf('The MCP server "%s" has no endpoint.', $server->getTitle()));
        }

        $timeout = $this->timeoutSeconds();

        $client = Client::builder()
            ->setClientInfo(self::CLIENT_NAME, self::CLIENT_VERSION)
            ->setInitTimeout($timeout)
            ->setRequestTimeout($timeout)
            // One attempt and no retry: a retry multiplies the timeout by three inside a request
            // somebody is waiting for, and the caller of this class - the catalogue refresh or a
            // tool call - is in a better position to decide that trying again is worth it.
            ->setMaxRetries(1)
            ->build();

        $headers = ['Accept' => 'application/json, text/event-stream'];

        if ($server->getAuthToken() !== '') {
            $headers['Authorization'] = 'Bearer ' . $server->getAuthToken();
        }

        $factory = self::psrFactory();

        $http_client = new Psr18Client(
            HttpClient::create(['timeout' => $timeout, 'max_duration' => $timeout * 2]),
            $factory instanceof \Psr\Http\Message\ResponseFactoryInterface ? $factory : null,
            $factory,
        );

        try {
            $client->connect(new HttpTransport(
                $endpoint,
                $headers,
                $http_client,
                $factory,
                $factory,
            ));
        } catch (\Throwable $e) {
            throw new McpException(
                sprintf('Could not connect to "%s": %s', $endpoint, $e->getMessage()),
                0,
                $e,
            );
        }

        return $client;
    }

    /**
     * A PSR-17 factory from what ILIAS ships, rather than from discovery.
     *
     * @throws McpException when ILIAS ships no PSR-17 implementation at all
     */
    private static function psrFactory(): RequestFactoryInterface&StreamFactoryInterface
    {
        if (class_exists(NyholmFactory::class)) {
            return new NyholmFactory();
        }

        if (class_exists(GuzzleFactory::class)) {
            return new GuzzleFactory();
        }

        throw new McpException(
            'No PSR-17 HTTP factory is available. MCP needs one of nyholm/psr7 or guzzlehttp/psr7, '
            . 'both of which ILIAS normally ships.',
        );
    }
}
