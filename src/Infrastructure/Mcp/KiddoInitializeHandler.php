<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp;

use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Implementation;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\InitializeRequest;
use Mcp\Schema\Result\InitializeResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Negotiates MCP protocol version for ElevenLabs and other Streamable HTTP clients.
 *
 * The SDK default falls back to 2025-11-25 when no version is configured, which breaks
 * clients that request 2025-03-26. This handler echoes a supported client version.
 *
 * @implements RequestHandlerInterface<InitializeResult>
 */
final readonly class KiddoInitializeHandler implements RequestHandlerInterface
{
    public function __construct(
        #[Autowire('%kiddo.mcp.name%')]
        private string $app,
        #[Autowire('%kiddo.mcp.version%')]
        private string $version,
        #[Autowire('%kiddo.mcp.description%')]
        private ?string $description,
        #[Autowire('%kiddo.mcp.instructions%')]
        private ?string $instructions,
    ) {}

    #[\Override]
    public function supports(Request $request): bool
    {
        return $request instanceof InitializeRequest;
    }

    /**
     * @return Response<InitializeResult>
     */
    #[\Override]
    public function handle(Request $request, SessionInterface $session): Response
    {
        \assert($request instanceof InitializeRequest, 'Initialize handler requires an initialize request.');

        $session->set('client_info', $request->clientInfo->jsonSerialize());
        $session->set('client_capabilities', $request->capabilities->jsonSerialize());
        $session->set('protocol_version', $request->protocolVersion);

        $negotiated = $this->negotiateProtocolVersion($request->protocolVersion);
        $session->set('negotiated_protocol_version', $negotiated->value);

        return new Response(
            $request->getId(),
            new InitializeResult(
                // Advertise only what the server actually implements. The chat tool
                // loader registers tools and nothing else — no prompts, resources,
                // logging sink or completion provider. Advertising them invited
                // ElevenLabs to issue resources/subscribe & prompts/list calls that
                // suspend a Fiber and push the POST onto the SSE streaming path,
                // which hangs the single Swoole HTTP worker until the client's
                // 30s tool timeout fires.
                // Spell the others out: mcp/sdk 0.9 defaults resources and prompts to true.
                new ServerCapabilities(
                    tools: true,
                    toolsListChanged: true,
                    resources: false,
                    prompts: false,
                    logging: false,
                    completions: false,
                ),
                new Implementation($this->app, $this->version, $this->description),
                $this->instructions,
                null,
                $negotiated,
            ),
        );
    }

    private function negotiateProtocolVersion(string $clientVersion): ProtocolVersion
    {
        return ProtocolVersion::tryFrom($clientVersion) ?? ProtocolVersion::V2025_03_26;
    }
}
