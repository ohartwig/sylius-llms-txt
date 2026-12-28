<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusLlmsTxt\Tests\Controller;

use Koh\SyliusAgentContracts\Context\AgentContext;
use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusAgentContracts\Registry\AgentEndpointRegistry;
use Koh\SyliusAgentContracts\Registry\LlmsTxtSectionRegistry;
use Koh\SyliusLlmsTxt\Controller\LlmsTxtController;
use Koh\SyliusLlmsTxt\Generator\LlmsFullGenerator;
use Koh\SyliusLlmsTxt\Generator\LlmsTxtGenerator;
use Koh\SyliusLlmsTxt\Storage\LlmsTxtStore;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductTranslationInterface;
use Sylius\Component\Core\Repository\ProductRepositoryInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Both documents are generated on demand behind the store's cache. The
 * expanded one is bounded by LlmsFullGenerator (product count and byte
 * budget); what is pinned down here is that a request builds it at most once
 * per channel, locale and TTL, so an agent cannot make the shop walk the
 * catalogue on every request.
 */
final class LlmsTxtControllerTest extends TestCase
{
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    public function testIndexServesTheGeneratedDocumentAsPlainText(): void
    {
        $response = $this->controller()->index(new Request());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('# Tenant A Shop', (string) $response->getContent());
    }

    /**
     * Discovery documents are read cross-origin by in-browser agents and must
     * never be sniffed into something else.
     */
    public function testDiscoveryHeadersAreSet(): void
    {
        $response = $this->controller()->index(new Request());

        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertNotNull($response->getEtag());
    }

    /** A returning crawler that sends If-None-Match must get a 304, not a rebuild. */
    public function testAConditionalRequestIsAnsweredWithNotModified(): void
    {
        $etag = (string) $this->controller()->index(new Request())->getEtag();

        $conditional = new Request();
        $conditional->headers->set('If-None-Match', $etag);

        $response = $this->controller()->index($conditional);

        self::assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode());
    }

    /** The store is read first: the whole point of caching the short document. */
    public function testIndexServesTheCachedDocumentWithoutRegenerating(): void
    {
        $this->store()->put($this->key('koh_llms_txt', 'WEB_DE', 'de_DE'), "# From the cache\n");

        $response = $this->controller()->index(new Request());

        self::assertSame("# From the cache\n", $response->getContent());
    }

    public function testIndexWarmsTheCacheOnAMiss(): void
    {
        $this->controller()->index(new Request());

        self::assertNotNull($this->store()->find($this->key('koh_llms_txt', 'WEB_DE', 'de_DE')));
    }

    /**
     * Cache keys carry the channel code, so one channel can never be served
     * another's document — the classic multi-channel bug.
     */
    public function testEachChannelGetsItsOwnCacheEntry(): void
    {
        $this->controller()->index(new Request());
        $this->controller(channelCode: 'WEB_AT', channelName: 'Tenant B Shop', localeCode: 'de_AT')->index(new Request());

        self::assertStringContainsString('Tenant A Shop', (string) $this->store()->find($this->key('koh_llms_txt', 'WEB_DE', 'de_DE')));
        self::assertStringContainsString('Tenant B Shop', (string) $this->store()->find($this->key('koh_llms_txt', 'WEB_AT', 'de_AT')));
    }

    public function testFullServesTheDumpedDocumentAsMarkdown(): void
    {
        $this->store()->put($this->key('koh_llms_full', 'WEB_DE', 'de_DE'), "# Tenant A Shop\n\n## Products\n");

        $response = $this->controller()->full(new Request());

        self::assertSame('text/markdown; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('## Products', (string) $response->getContent());
    }

    /**
     * On a miss the expanded document is built, with the products, and stored
     * under the full key: before 2026-12-28 it was served from the store only,
     * and a shop whose dump never reached the answering pod served the short
     * document as its "full" one.
     */
    public function testFullIsBuiltOnAMissAndCarriesTheProducts(): void
    {
        $response = $this->controller(products: 2)->full(new Request());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/markdown; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('# Tenant A Shop', (string) $response->getContent());
        self::assertStringContainsString('## Products', (string) $response->getContent());
        self::assertStringContainsString('### Produkt 2', (string) $response->getContent());
        self::assertNotNull($this->store()->find($this->key('koh_llms_full', 'WEB_DE', 'de_DE')));
    }

    /** At most one catalogue query per channel, locale and TTL, whatever the request rate. */
    public function testFullQueriesTheCatalogueOnlyOnceWhileCached(): void
    {
        $controller = $this->controller(products: 2, expectedQueries: 1);

        $first = (string) $controller->full(new Request())->getContent();
        $second = (string) $controller->full(new Request())->getContent();

        self::assertSame($first, $second);
    }

    /**
     * Without the generator wired (an older service definition) the short
     * document is served, as before: the link in llms.txt must not dangle.
     */
    public function testWithoutTheGeneratorFullFallsBackToTheShortDocument(): void
    {
        $response = $this->controller()->full(new Request());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('# Tenant A Shop', (string) $response->getContent());
        self::assertStringNotContainsString('## Products', (string) $response->getContent());
        self::assertNull($this->store()->find($this->key('koh_llms_full', 'WEB_DE', 'de_DE')));
    }

    /** A dumped full document belongs to one channel only. */
    public function testFullDoesNotServeAnotherChannelsDump(): void
    {
        $this->store()->put($this->key('koh_llms_full', 'WEB_AT', 'de_AT'), "# Tenant B Shop\n\n## Products\n");

        $response = $this->controller()->full(new Request());

        self::assertStringNotContainsString('Tenant B Shop', (string) $response->getContent());
        self::assertStringContainsString('Tenant A Shop', (string) $response->getContent());
    }

    private function store(): LlmsTxtStore
    {
        return new LlmsTxtStore($this->cache);
    }

    private function controller(
        string $channelCode = 'WEB_DE',
        string $channelName = 'Tenant A Shop',
        string $localeCode = 'de_DE',
        ?int $products = null,
        ?int $expectedQueries = null,
    ): LlmsTxtController {
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn($channelCode);
        $channel->method('getName')->willReturn($channelName);

        $context = new AgentContext($channel, 'https://shop.example.com', $localeCode, [$localeCode]);

        $factory = $this->createMock(AgentContextFactoryInterface::class);
        $factory->method('create')->willReturn($context);

        $generator = new LlmsTxtGenerator(new LlmsTxtSectionRegistry([]), new AgentEndpointRegistry([]));
        $full = null;
        if (null !== $products) {
            $repository = $this->createMock(ProductRepositoryInterface::class);
            $expectation = null === $expectedQueries ? $repository->expects(self::any()) : $repository->expects(self::exactly($expectedQueries));
            $expectation->method('findLatestByChannel')->willReturn($this->products($products));
            $full = new LlmsFullGenerator($generator, $repository);
        }

        return new LlmsTxtController($generator, $this->store(), $factory, new AgentJsonResponder(), $full);
    }

    /** @return list<ProductInterface> */
    private function products(int $count): array
    {
        $products = [];
        for ($i = 1; $i <= $count; ++$i) {
            $translation = $this->createMock(ProductTranslationInterface::class);
            $translation->method('getName')->willReturn('Produkt '.$i);
            $translation->method('getSlug')->willReturn('produkt-'.$i);
            $translation->method('getShortDescription')->willReturn('Beschreibung '.$i);

            $product = $this->createMock(ProductInterface::class);
            $product->method('getTranslation')->willReturn($translation);
            $product->method('getCode')->willReturn('CODE-'.$i);
            $products[] = $product;
        }

        return $products;
    }

    /**
     * The key a document is stored under. It comes from AgentContext::cacheKey()
     * and includes a hash of the base URL, so tests must not spell it out.
     */
    private function key(string $prefix, string $channelCode, string $locale): string
    {
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn($channelCode);

        return (new AgentContext($channel, 'https://shop.example.com', $locale, [$locale]))->cacheKey($prefix);
    }
}
