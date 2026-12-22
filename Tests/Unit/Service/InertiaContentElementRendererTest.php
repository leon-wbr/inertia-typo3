<?php

declare(strict_types=1);

namespace LeonWbr\Inertia\Tests\Unit\Service;

use LeonWbr\Inertia\Service\InertiaContentElementRenderer;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Domain\RecordFactory;
use TYPO3\CMS\Core\Domain\RecordInterface;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Cache\CacheInstruction;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\Page\PageParts;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class InertiaContentElementRendererTest extends UnitTestCase
{
    private const ROW = ['uid' => 7, 'CType' => 'text'];

    /**
     * @param array<string, mixed> $properties
     */
    private function renderer(array $properties): InertiaContentElementRenderer
    {
        $record = $this->createStub(RecordInterface::class);
        $record->method('toArray')->willReturn($properties);
        $recordFactory = $this->createStub(RecordFactory::class);
        $recordFactory->method('createResolvedRecordFromDatabaseRow')->willReturn($record);

        return new InertiaContentElementRenderer($recordFactory);
    }

    private function cObj(string $html = '<p>html</p>'): ContentObjectRenderer
    {
        $cObj = $this->createStub(ContentObjectRenderer::class);
        $cObj->method('cObjGetSingle')->willReturn($html);

        return $cObj;
    }

    #[Test]
    public function allowPropertiesLimitsTheCamelCasedData(): void
    {
        $result = $this->renderer([
            'uid' => 7,
            'header' => 'Title',
            'header_layout' => 2,
            'pi_flexform' => '<xml>secret</xml>',
            'l18n_diffsource' => 'serialized',
        ])->renderRecord(self::ROW, $this->cObj(), ['uid', 'header', 'header_layout']);

        self::assertSame(['uid' => 7, 'header' => 'Title', 'headerLayout' => 2], $result['data']);
    }

    #[Test]
    public function emptyAllowPropertiesKeepsEverything(): void
    {
        $result = $this->renderer(['uid' => 7, 'space_before_class' => ''])->renderRecord(self::ROW, $this->cObj());

        self::assertSame(['uid' => 7, 'spaceBeforeClass' => ''], $result['data']);
    }

    #[Test]
    public function camelCaseCanBeTurnedOff(): void
    {
        $result = $this->renderer(['header_layout' => 1])->renderRecord(self::ROW, $this->cObj(), [], false);

        self::assertSame(['header_layout' => 1], $result['data']);
    }

    #[Test]
    public function rendersTheHtmlFallback(): void
    {
        $result = $this->renderer([])->renderRecord(self::ROW, $this->cObj('<div>text</div>'));

        self::assertSame('text', $result['CType']);
        self::assertSame('<div>text</div>', $result['html']);
    }

    #[Test]
    public function skipsTheHtmlForTypesWithAComponent(): void
    {
        $cObj = $this->createMock(ContentObjectRenderer::class);
        $cObj->expects(self::never())->method('cObjGetSingle');

        $result = $this->renderer([])->renderRecord(self::ROW, $cObj, [], true, false);

        self::assertNull($result['html']);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function renderHtml(string $html, array $attributes): ?string
    {
        $request = new ServerRequest('https://website.local/');
        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }
        $cObj = $this->createStub(ContentObjectRenderer::class);
        $cObj->method('cObjGetSingle')->willReturn($html);
        $cObj->method('getRequest')->willReturn($request);

        return $this->renderer([])->renderRecord(self::ROW, $cObj)['html'];
    }

    private static function marker(string $digit): string
    {
        return '<!--INT_SCRIPT.' . str_repeat($digit, 32) . '-->';
    }

    /**
     * @return array<string, mixed>
     */
    private static function part(string $digit, string $type): array
    {
        return [
            'substKey' => 'INT_SCRIPT.' . str_repeat($digit, 32),
            'type' => $type,
            'conf' => ['key' => $digit],
            'cObjData' => serialize(['data' => ['uid' => $digit]]),
            'content' => 'content',
            'postUserFunc' => 'Plugin->render',
        ];
    }

    #[Test]
    public function uncachedPartsAreFilledInAndTurnThePageCacheOff(): void
    {
        $pageParts = new PageParts();
        // TYPO3 registers its nonce handler without a key.
        $pageParts->addNotCachedContentElement(['substKey' => null, 'target' => 'nonce']);
        foreach (['1' => 'COA', '2' => 'FUNC', '3' => 'POSTUSERFUNC', '4' => 'UNKNOWN'] as $digit => $type) {
            $pageParts->addNotCachedContentElement(self::part((string)$digit, $type));
        }
        $cacheInstruction = new CacheInstruction();

        // The COA has the USER inside it.
        foreach (['1' => ['COA', '[' . self::marker('2') . ']'], '2' => ['USER', 'user']] as $digit => [$name, $html]) {
            $partCObj = $this->createMock(ContentObjectRenderer::class);
            $partCObj->expects(self::once())->method('setRequest');
            $partCObj->expects(self::once())->method('updateState')->with(['data' => ['uid' => (string)$digit]]);
            $partCObj->expects(self::once())->method('cObjGetSingle')->with($name, ['key' => (string)$digit])->willReturn($html);
            $partCObj->method('getRequest')->willReturn(
                (new ServerRequest('https://website.local/'))->withAttribute('frontend.page.parts', $pageParts),
            );
            GeneralUtility::addInstance(ContentObjectRenderer::class, $partCObj);
        }
        $partCObj = $this->createMock(ContentObjectRenderer::class);
        $partCObj->expects(self::once())->method('callUserFunction')->with('Plugin->render', ['key' => '3'], 'content')->willReturn(3);
        GeneralUtility::addInstance(ContentObjectRenderer::class, $partCObj);
        GeneralUtility::addInstance(ContentObjectRenderer::class, $this->createStub(ContentObjectRenderer::class));

        $html = $this->renderHtml(
            '<p>' . self::marker('1') . self::marker('3') . self::marker('4') . self::marker('5') . '</p>',
            ['frontend.page.parts' => $pageParts, 'frontend.cache.instruction' => $cacheInstruction],
        );

        self::assertSame('<p>[user]3</p>', $html);
        self::assertFalse($cacheInstruction->isCachingAllowed());
    }

    #[Test]
    public function cachedElementsLeaveThePageCacheOn(): void
    {
        $cacheInstruction = new CacheInstruction();

        self::assertSame('<p>html</p>', $this->renderHtml('<p>html</p>', ['frontend.cache.instruction' => $cacheInstruction]));
        self::assertTrue($cacheInstruction->isCachingAllowed());
    }

    #[Test]
    public function uncachedPartsStayWhenThePageHasNoRegistry(): void
    {
        self::assertSame(self::marker('1'), $this->renderHtml(self::marker('1'), []));
    }

    #[Test]
    public function relationsAndDatesBecomePlainValues(): void
    {
        $related = $this->createStub(RecordInterface::class);
        $related->method('toArray')->willReturn(['uid' => 3, 'item_title' => 'Child']);

        $result = $this->renderer([
            'items' => new \ArrayIterator([$related]),
            'date' => new \DateTimeImmutable('2026-11-03T10:00:00+00:00'),
        ])->renderRecord(self::ROW, $this->cObj());

        self::assertSame([['uid' => 3, 'itemTitle' => 'Child']], $result['data']['items']);
        self::assertSame('2026-11-03T10:00:00+00:00', $result['data']['date']);
    }
}
