<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusLlmsTxt\Controller;

use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusLlmsTxt\Generator\LlmsFullGenerator;
use Koh\SyliusLlmsTxt\Generator\LlmsTxtGenerator;
use Koh\SyliusLlmsTxt\Storage\LlmsTxtStore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves /llms.txt and /llms-full.txt.
 *
 * Both are generated on demand behind the store's cache (one build per
 * channel, locale and TTL). llms-full.txt used to be served from the store
 * only, filled by `koh:agent:llms:dump`, so that no request could make the
 * shop walk the catalogue. That rule assumed a long-running process to run
 * the dump; under scale to zero, with a per-pod cache and no prewarming, the
 * dump never reaches the pod that answers, and every shop served the short
 * document as its "full" one. The build is bounded instead (max_products
 * and max_bytes, LlmsFullGenerator) and cached, so a request costs at most
 * one bounded product query per pod and TTL.
 */
final class LlmsTxtController
{
    public function __construct(
        private readonly LlmsTxtGenerator $generator,
        private readonly LlmsTxtStore $store,
        private readonly AgentContextFactoryInterface $contextFactory,
        private readonly AgentJsonResponder $responder,
        private readonly ?LlmsFullGenerator $fullGenerator = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $context = $this->contextFactory->create();

        $body = $this->store->get(
            $context->cacheKey('koh_llms_txt'),
            fn (): string => $this->generator->generate($context),
        );

        return $this->responder->respondWithBody($body, 'text/plain', request: $request);
    }

    public function full(Request $request): Response
    {
        $context = $this->contextFactory->create();

        // Without the generator wired (an older service definition), as
        // before: a dumped document, else the short one, so the link in
        // llms.txt does not dangle.
        $full = $this->fullGenerator;
        if (null === $full) {
            $body = $this->store->find($context->cacheKey('koh_llms_full'))
                ?? $this->store->get($context->cacheKey('koh_llms_txt'), fn (): string => $this->generator->generate($context));
        } else {
            $body = $this->store->get($context->cacheKey('koh_llms_full'), static fn (): string => $full->generate($context));
        }

        return $this->responder->respondWithBody($body, 'text/markdown', request: $request);
    }
}
