<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\AbstractAdminController;
use App\Controller\Admin\AdminShell;
use App\Controller\Admin\CommentsController;
use App\Controller\Admin\MultiIPController;
use App\Controller\Admin\RightsController;
use App\Game\Core\EndOfRequest;
use App\Game\Enum\AuthLevel;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Every admin menu tab is gated by its own right, and the controller behind it checks the same right: what the menu shows
 * is exactly what the page opens, and the rights editor offers exactly the rights in use.
 */
final class AdminRightsMatrixTest extends GameTestCase
{
    /** @param array<string, int> $rights */
    private function asStaff(array $rights): void
    {
        [$user] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $user['rights'] = $rights;
        $this->state->USER = $user;
        $this->state->universeEmulated = 1;
        $this->state->requestPost = [];
        $this->state->requestQuery = [];
        $this->state->requestInput = [];
        $this->state->requestServer = ['REQUEST_METHOD' => 'GET'] + ($this->state->requestServer ?? []);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
    }

    /** Runs the permission part of the page (former constructor); true when the page would open. */
    private function opens(string $class): bool
    {
        /** @var AbstractAdminController $controller */
        $controller = $this->newController($class)->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        try {
            (function (): void {
                $this->construct();
            })->call($controller);
        } catch (EndOfRequest $end) {
            $this->assertSame(403, $end->getResponse()?->getStatusCode());

            return false;
        }

        return true;
    }

    private function newController(string $class): AbstractAdminController
    {
        $reflection = new \ReflectionClass($class);

        return $reflection->getConstructor() === null || $reflection->getConstructor()->getNumberOfRequiredParameters() === 0
            ? new $class()
            : $reflection->newInstanceWithoutConstructor();
    }

    private function controllerOf(string $route): string
    {
        $default = (string) self::container()->get('router')->getRouteCollection()->get($route)?->getDefault('_controller');

        return explode('::', $default)[0];
    }

    /** @return list<array{0: string, 1: ?string, 2: string}> page, right, route of every tab of the menu */
    private function menuTabs(): array
    {
        $menu = (new \ReflectionClass(AdminShell::class))->getReflectionConstant('MENU')->getValue();
        $tabs = [];
        foreach ($menu as $entries) {
            foreach ($entries as [, , $entryTabs]) {
                foreach ($entryTabs as $tab) {
                    $tabs[] = [$tab[0], $tab[3], $tab[4]];
                }
            }
        }

        return $tabs;
    }

    public function testModeratorWithOnlyCommentsOpensCommentsButNotMultiIp(): void
    {
        $this->asStaff(['ShowCommentsPage' => 1]);

        $this->assertTrue($this->opens(CommentsController::class));
        $this->assertFalse($this->opens(MultiIPController::class));
    }

    public function testOldSharedRightNoLongerOpensTheSplitPages(): void
    {
        $this->asStaff(['ShowMultiIPPage' => 1, 'ShowAbuseReportPage' => 1]);

        $this->assertTrue($this->opens(MultiIPController::class));
        foreach (['admin_comments_show', 'admin_analytics_show', 'admin_config_planets_show', 'admin_chat_show', 'admin_abuse_reviews_show'] as $route) {
            $this->assertFalse($this->opens($this->controllerOf($route)), $route);
        }
    }

    public function testEveryMenuTabIsGatedByTheSameRightAsItsController(): void
    {
        $checked = 0;
        foreach ($this->menuTabs() as [$page, $right, $route]) {
            $class = $this->controllerOf($route);
            $this->assertNotSame('', $class, "route $route has a controller");
            if ($right === null || str_ends_with($class, 'SupportController')) {
                continue; // open to every admin / owned by the ticket package
            }
            $rights = array_fill_keys(explode('|', $right), 1);
            $this->asStaff($rights);
            $this->assertTrue($this->opens($class), "$page opens with $right");
            $this->asStaff(['ShowSomethingElsePage' => 1]);
            $this->assertFalse($this->opens($class), "$page is refused without $right");
            $checked++;
        }
        $this->assertGreaterThan(40, $checked);
    }

    public function testEveryPageHasItsOwnRightAndTheEditorListsExactlyTheUsedRights(): void
    {
        $perRight = [];
        foreach ($this->menuTabs() as [$page, $right]) {
            foreach (array_filter(explode('|', (string) $right)) as $one) {
                $perRight[$one][$page] = true;
            }
        }
        foreach ($perRight as $right => $pages) {
            $this->assertCount(1, $pages, "right $right is shared by " . implode(', ', array_keys($pages)));
        }

        $groups = (function (): array {
            return $this->rightsGroups();
        })->call((new RightsController())->withGameServices($this->db, $this->configs, $this->state));
        $files = array_merge(...array_map(static fn(array $group): array => array_column($group['rows'], 'right'), $groups));
        foreach (array_keys($perRight) as $right) {
            $this->assertContains($right, $files, "$right is a row of the rights editor");
        }
        foreach (['ShowCommentsPage', 'ShowAnalyticsPage', 'ShowConfigPlanetsPage', 'ShowChatPage', 'ShowAbuseReviewsPage'] as $right) {
            $this->assertContains($right, $files);
        }
        $this->assertSame($files, array_values(array_unique($files)));
        $this->assertNotContains('ShowOverviewPage', $files);
        $this->assertNotContains('ShowMenuPage', $files);
    }
}
