<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Twig;

use App\Application\Repository\LessonMetadataRepositoryInterface;
use App\Application\Repository\MenuHookLinkRepositoryInterface;
use App\Application\Repository\PostRepositoryInterface;
use App\Entity\MenuHookLink;
use App\Entity\MenuHookLinkTarget;
use App\Entity\Post;
use App\Entity\PostVisibility;
use App\Entity\User;
use App\UserInterface\Twig\MenuHookExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class MenuHookExtensionTest extends TestCase
{
    public function testLinksForReturnsEmptyListWhenNoLinksConfigured(): void
    {
        $extension = new MenuHookExtension(
            $this->createMockRepository([]),
            $this->createStub(PostRepositoryInterface::class),
            $this->createStub(LessonMetadataRepositoryInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Security::class),
        );

        $links = $extension->linksFor('main_nav_extra');

        static::assertSame([], $links);
    }

    public function testLinksForReturnsUrlTargetsAsIs(): void
    {
        $mockLink = new MenuHookLink('main_nav_extra', 0, MenuHookLinkTarget::URL, 'https://example.com', 'Example');
        $extension = new MenuHookExtension(
            $this->createMockRepository([$mockLink]),
            $this->createStub(PostRepositoryInterface::class),
            $this->createStub(LessonMetadataRepositoryInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Security::class),
        );

        $links = $extension->linksFor('main_nav_extra');

        static::assertCount(1, $links);
        static::assertSame('Example', $links[0]['label']);
        static::assertSame('https://example.com', $links[0]['url']);
    }

    public function testLinksForFiltersOutUnpublishedPosts(): void
    {
        $mockLink = new MenuHookLink('main_nav_extra', 0, MenuHookLinkTarget::POST, 'unpublished-article', 'Article');
        $postRepository = $this->createMock(PostRepositoryInterface::class);
        $postRepository
            ->expects(static::once())
            ->method('findOnePublishedBySlug')
            ->with('unpublished-article', static::anything())
            ->willReturn(null);

        $extension = new MenuHookExtension(
            $this->createMockRepository([$mockLink]),
            $postRepository,
            $this->createStub(LessonMetadataRepositoryInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Security::class),
        );

        $links = $extension->linksFor('main_nav_extra');

        static::assertCount(0, $links);
    }

    public function testLinksForFiltersOutNonexistentWorkshops(): void
    {
        $mockLink = new MenuHookLink(
            'main_nav_extra',
            0,
            MenuHookLinkTarget::WORKSHOP,
            'nonexistent-workshop',
            'Workshop',
        );
        $workshopRepository = $this->createMock(LessonMetadataRepositoryInterface::class);
        $workshopRepository
            ->expects(static::once())
            ->method('slugExists')
            ->with('nonexistent-workshop')
            ->willReturn(false);

        $extension = new MenuHookExtension(
            $this->createMockRepository([$mockLink]),
            $this->createStub(PostRepositoryInterface::class),
            $workshopRepository,
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Security::class),
        );

        $links = $extension->linksFor('main_nav_extra');

        static::assertCount(0, $links);
    }

    public function testLinksForFiltersOutPostsNotVisibleToViewer(): void
    {
        $mockLink = new MenuHookLink('main_nav_extra', 0, MenuHookLinkTarget::POST, 'staff-only-article', 'Article');
        $post = new Post('Staff-only article', new User('author@example.test', 'Author'), 'staff-only-article');
        $post->setVisibility(PostVisibility::STAFF_ONLY);

        $postRepository = $this->createMock(PostRepositoryInterface::class);
        $postRepository
            ->expects(static::atLeastOnce())
            ->method('findOnePublishedBySlug')
            ->with('staff-only-article', static::anything())
            ->willReturn($post);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(null);
        $security->expects(static::atLeastOnce())->method('isGranted')->with('ROLE_HOST')->willReturn(false);

        $extension = new MenuHookExtension(
            $this->createMockRepository([$mockLink]),
            $postRepository,
            $this->createStub(LessonMetadataRepositoryInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $security,
        );

        $links = $extension->linksFor('main_nav_extra');

        static::assertCount(0, $links);
    }

    public function testLinksForIncludesPostsVisibleToViewer(): void
    {
        $mockLink = new MenuHookLink('main_nav_extra', 0, MenuHookLinkTarget::POST, 'staff-only-article', 'Article');
        $post = new Post('Staff-only article', new User('author@example.test', 'Author'), 'staff-only-article');
        $post->setVisibility(PostVisibility::STAFF_ONLY);

        $postRepository = $this->createMock(PostRepositoryInterface::class);
        $postRepository
            ->expects(static::atLeastOnce())
            ->method('findOnePublishedBySlug')
            ->with('staff-only-article', static::anything())
            ->willReturn($post);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(new User('staff@example.test', 'Staff'));
        $security->expects(static::atLeastOnce())->method('isGranted')->with('ROLE_HOST')->willReturn(true);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://kiddo.test/blog/staff-only-article');

        $extension = new MenuHookExtension(
            $this->createMockRepository([$mockLink]),
            $postRepository,
            $this->createStub(LessonMetadataRepositoryInterface::class),
            $urlGenerator,
            $security,
        );

        $links = $extension->linksFor('main_nav_extra');

        static::assertCount(1, $links);
        static::assertSame('https://kiddo.test/blog/staff-only-article', $links[0]['url']);
    }

    private function createMockRepository(array $links): MenuHookLinkRepositoryInterface
    {
        $repository = $this->createStub(MenuHookLinkRepositoryInterface::class);
        $repository->method('findActiveForSlot')->willReturn($links);

        return $repository;
    }
}
