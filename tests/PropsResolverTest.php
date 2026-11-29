<?php

namespace Inertia\Tests;

use ArrayObject;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as BaseResponse;
use Inertia\DevTools\RequestRecorder;
use Inertia\Inertia;
use Inertia\MergeProp;
use Inertia\PropertyContext;
use Inertia\ProvidesInertiaProperties;
use Inertia\ProvidesInertiaProperty;
use Inertia\ProvidesScrollMetadata;
use Inertia\RenderContext;
use Inertia\Response;
use Inertia\ScrollProp;
use Inertia\Tests\Enums\UnitEnum;
use JsonSerializable;
use stdClass;

class PropsResolverTest extends TestCase
{
    public function test_nested_closure_is_resolved(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => fn () => ['user' => 'Jonathan'],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
    }

    public function test_nested_closure_inside_array_is_resolved(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'user' => fn () => 'Jonathan',
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
    }

    public function test_nested_provides_inertia_properties_is_resolved(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                new class implements ProvidesInertiaProperties
                {
                    public function toInertiaProperties(RenderContext $context): iterable
                    {
                        return ['user' => 'Jonathan', 'role' => 'admin'];
                    }
                },
                'team' => 'Inertia',
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertSame('admin', $page['props']['auth']['role']);
        $this->assertSame('Inertia', $page['props']['auth']['team']);
    }

    public function test_nested_provides_inertia_properties_with_prop_types(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                new class implements ProvidesInertiaProperties
                {
                    public function toInertiaProperties(RenderContext $context): iterable
                    {
                        return [
                            'user' => 'Jonathan',
                            'permissions' => Inertia::optional(fn () => ['manage-users']),
                        ];
                    }
                },
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertArrayNotHasKey('permissions', $page['props']['auth']);
    }

    public function test_nested_provides_inertia_properties_with_prop_types_on_partial_request(): void
    {
        $page = $this->makePage(
            $this->makePartialRequest('auth.permissions'),
            [
                'auth' => [
                    new class implements ProvidesInertiaProperties
                    {
                        public function toInertiaProperties(RenderContext $context): iterable
                        {
                            return [
                                'user' => 'Jonathan',
                                'permissions' => Inertia::optional(fn () => ['manage-users']),
                            ];
                        }
                    },
                ],
            ],
        );

        $this->assertArrayNotHasKey('user', $page['props']['auth']);
        $this->assertSame(['manage-users'], $page['props']['auth']['permissions']);
    }

    public function test_nested_always_prop_is_resolved(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'user' => Inertia::always(fn () => 'Jonathan'),
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
    }

    public function test_nested_merge_prop_is_resolved(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
            ],
        ]);

        $this->assertSame([['id' => 1]], $page['props']['feed']['posts']);
    }

    public function test_nested_once_prop_is_resolved_on_initial_load(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'config' => [
                'locale' => Inertia::once(fn () => 'en'),
            ],
        ]);

        $this->assertSame('en', $page['props']['config']['locale']);
    }

    public function test_nested_optional_prop_is_excluded_from_initial_load(): void
    {
        $resolved = false;

        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'user' => 'Jonathan',
                'permissions' => Inertia::optional(function () use (&$resolved) {
                    $resolved = true;

                    return ['admin'];
                }),
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertArrayNotHasKey('permissions', $page['props']['auth']);
        $this->assertFalse($resolved, 'OptionalProp closure should not be resolved on initial load');
    }

    public function test_nested_defer_prop_is_excluded_from_initial_load(): void
    {
        $resolved = false;

        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'user' => 'Jonathan',
                'notifications' => Inertia::defer(function () use (&$resolved) {
                    $resolved = true;

                    return [];
                }),
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertArrayNotHasKey('notifications', $page['props']['auth']);
        $this->assertFalse($resolved, 'DeferProp closure should not be resolved on initial load');
    }

    public function test_rescued_defer_prop_is_omitted_and_metadata_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('auth.notifications'), [
            'auth' => [
                'notifications' => Inertia::defer(function () {
                    throw new \RuntimeException('Rescue this deferred prop');
                }, rescue: true),
            ],
        ]);

        $this->assertArrayNotHasKey('notifications', $page['props']['auth']);
        $this->assertSame(['auth.notifications'], $page['rescuedProps']);
    }

    public function test_rescued_defer_prop_returned_from_closure_is_omitted_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('stats'), [
            'stats' => fn () => Inertia::defer(function () {
                throw new \RuntimeException('Rescue this deferred prop');
            }, rescue: true),
        ]);

        $this->assertArrayNotHasKey('stats', $page['props']);
        $this->assertSame(['stats'], $page['rescuedProps']);
    }

    public function test_rescued_defer_prop_is_omitted_when_provides_inertia_property_throws(): void
    {
        $page = $this->makePage($this->makePartialRequest('stats'), [
            'stats' => Inertia::defer(function () {
                return new class implements ProvidesInertiaProperty
                {
                    public function toInertiaProperty(PropertyContext $prop): mixed
                    {
                        throw new \RuntimeException('Failed to resolve stats');
                    }
                };
            }, rescue: true),
        ]);

        $this->assertArrayNotHasKey('stats', $page['props']);
        $this->assertSame(['stats'], $page['rescuedProps']);
    }

    public function test_excluded_props_are_not_resolved_on_initial_load(): void
    {
        $optionalResolved = false;
        $deferResolved = false;

        $page = $this->makePage(Request::create('/'), [
            'name' => 'Jonathan',
            'permissions' => Inertia::optional(function () use (&$optionalResolved) {
                $optionalResolved = true;

                return ['admin'];
            }),
            'notifications' => Inertia::defer(function () use (&$deferResolved) {
                $deferResolved = true;

                return ['You have a new follower'];
            }),
        ]);

        $this->assertSame('Jonathan', $page['props']['name']);
        $this->assertArrayNotHasKey('permissions', $page['props']);
        $this->assertArrayNotHasKey('notifications', $page['props']);
        $this->assertFalse($optionalResolved, 'OptionalProp closure should not be resolved on initial load');
        $this->assertFalse($deferResolved, 'DeferProp closure should not be resolved on initial load');
    }

    public function test_closure_returning_optional_prop_is_excluded_from_initial_load(): void
    {
        $resolved = false;

        $page = $this->makePage(Request::create('/'), [
            'auth' => fn () => [
                'user' => 'Jonathan',
                'permissions' => Inertia::optional(function () use (&$resolved) {
                    $resolved = true;

                    return ['admin'];
                }),
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertArrayNotHasKey('permissions', $page['props']['auth']);
        $this->assertFalse($resolved, 'OptionalProp closure should not be resolved on initial load'); // @phpstan-ignore method.impossibleType
    }

    public function test_closure_returning_defer_prop_is_excluded_from_initial_load(): void
    {
        $resolved = false;

        $page = $this->makePage(Request::create('/'), [
            'auth' => fn () => [
                'user' => 'Jonathan',
                'notifications' => Inertia::defer(function () use (&$resolved) {
                    $resolved = true;

                    return [];
                }),
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertArrayNotHasKey('notifications', $page['props']['auth']);
        $this->assertFalse($resolved, 'DeferProp closure should not be resolved on initial load'); // @phpstan-ignore method.impossibleType
    }

    public function test_closure_returning_merge_prop_resolves_with_metadata(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'posts' => fn () => new MergeProp([['id' => 1]]),
        ]);

        $this->assertSame([['id' => 1]], $page['props']['posts']);
        $this->assertSame(['posts'], $page['mergeProps']);
    }

    public function test_closure_returning_once_prop_resolves_with_metadata(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'locale' => fn () => Inertia::once(fn () => 'en'),
        ]);

        $this->assertSame('en', $page['props']['locale']);
        $this->assertSame(['locale' => ['prop' => 'locale', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_closure_returning_defer_prop_collects_deferred_and_merge_metadata(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'posts' => fn () => (Inertia::defer(fn () => [['id' => 1]]))->merge(),
        ]);

        $this->assertArrayNotHasKey('posts', $page['props']);
        $this->assertSame(['default' => ['posts']], $page['deferredProps']);
        $this->assertSame(['posts'], $page['mergeProps']);
    }

    public function test_nested_optional_prop_is_included_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('auth.permissions'), [
            'auth' => [
                'user' => 'Jonathan',
                'permissions' => Inertia::optional(fn () => ['admin']),
            ],
        ]);

        $this->assertSame(['admin'], $page['props']['auth']['permissions']);
    }

    public function test_nested_defer_prop_is_included_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('auth.notifications'), [
            'auth' => [
                'user' => 'Jonathan',
                'notifications' => Inertia::defer(fn () => ['new message']),
            ],
        ]);

        $this->assertSame(['new message'], $page['props']['auth']['notifications']);
    }

    public function test_nested_always_prop_is_included_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('auth.user'), [
            'auth' => [
                'user' => 'Jonathan',
                'errors' => Inertia::always(fn () => ['name' => 'required']),
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertSame(['name' => 'required'], $page['props']['auth']['errors']);
    }

    public function test_top_level_always_prop_is_included_when_not_requested(): void
    {
        $page = $this->makePage($this->makePartialRequest('other'), [
            'other' => 'value',
            'errors' => Inertia::always(fn () => ['name' => 'required']),
        ]);

        $this->assertSame('value', $page['props']['other']);
        $this->assertSame(['name' => 'required'], $page['props']['errors']);
    }

    public function test_nested_merge_prop_is_included_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('feed.posts'), [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
            ],
        ]);

        $this->assertSame([['id' => 1]], $page['props']['feed']['posts']);
    }

    public function test_nested_prop_is_excluded_via_except_header(): void
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia' => 'true']);
        $request->headers->add(['X-Inertia-Partial-Component' => 'TestComponent']);
        $request->headers->add(['X-Inertia-Partial-Data' => 'auth']);
        $request->headers->add(['X-Inertia-Partial-Except' => 'auth.token']);

        $page = $this->makePage($request, [
            'auth' => [
                'user' => 'Jonathan',
                'token' => 'secret',
            ],
        ]);

        $this->assertSame('Jonathan', $page['props']['auth']['user']);
        $this->assertArrayNotHasKey('token', $page['props']['auth']);
    }

    public function test_partial_request_for_parent_resolves_all_nested_prop_types(): void
    {
        $page = $this->makePage($this->makePartialRequest('dashboard'), [
            'dashboard' => [
                'stats' => 'visible',
                'feed' => new MergeProp([['id' => 1]]),
                'notifications' => Inertia::defer(fn () => ['msg']),
                'settings' => Inertia::optional(fn () => ['theme' => 'dark']),
                'locale' => Inertia::once(fn () => 'en'),
            ],
        ]);

        $this->assertSame('visible', $page['props']['dashboard']['stats']);
        $this->assertSame([['id' => 1]], $page['props']['dashboard']['feed']);
        $this->assertSame(['msg'], $page['props']['dashboard']['notifications']);
        $this->assertSame(['theme' => 'dark'], $page['props']['dashboard']['settings']);
        $this->assertSame('en', $page['props']['dashboard']['locale']);
        $this->assertSame(['dashboard.feed'], $page['mergeProps']);
        $this->assertSame(['dashboard.locale' => ['prop' => 'dashboard.locale', 'expiresAt' => null]], $page['onceProps']);
        $this->assertArrayNotHasKey('deferredProps', $page);
    }

    public function test_nested_defer_prop_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'user' => 'Jonathan',
                'notifications' => Inertia::defer(fn () => []),
            ],
        ]);

        $this->assertSame(['default' => ['auth.notifications']], $page['deferredProps']);
    }

    public function test_nested_defer_prop_metadata_preserves_group(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'notifications' => Inertia::defer(fn () => [], 'sidebar'),
                'messages' => Inertia::defer(fn () => [], 'sidebar'),
            ],
        ]);

        $this->assertSame(['sidebar' => ['auth.notifications', 'auth.messages']], $page['deferredProps']);
    }

    public function test_closure_returning_defer_prop_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => fn () => [
                'user' => 'Jonathan',
                'notifications' => Inertia::defer(fn () => [], 'alerts'),
            ],
        ]);

        $this->assertSame(['alerts' => ['auth.notifications']], $page['deferredProps']);
    }

    public function test_nested_merge_prop_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
            ],
        ]);

        $this->assertSame(['feed.posts'], $page['mergeProps']);
    }

    public function test_nested_prepend_merge_prop_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => (new MergeProp([['id' => 1]]))->prepend(),
            ],
        ]);

        $this->assertSame(['feed.posts'], $page['prependProps']);
    }

    public function test_nested_deep_merge_prop_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'settings' => [
                'preferences' => (new MergeProp(['theme' => 'dark']))->deepMerge(),
            ],
        ]);

        $this->assertSame(['settings.preferences'], $page['deepMergeProps']);
    }

    public function test_nested_merge_prop_with_nested_path_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => (new MergeProp(['data' => [['id' => 1]]]))->append('data'),
            ],
        ]);

        $this->assertSame(['feed.posts.data'], $page['mergeProps']);
    }

    public function test_nested_merge_prop_with_match_on_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => (new MergeProp([['id' => 1]]))->matchOn('id')->deepMerge(),
            ],
        ]);

        $this->assertSame(['feed.posts'], $page['deepMergeProps']);
        $this->assertSame(['feed.posts.id'], $page['matchPropsOn']);
    }

    public function test_nested_defer_with_merge_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => (Inertia::defer(fn () => [['id' => 1]]))->merge(),
            ],
        ]);

        $this->assertSame(['default' => ['feed.posts']], $page['deferredProps']);
        $this->assertSame(['feed.posts'], $page['mergeProps']);
    }

    public function test_nested_merge_metadata_is_collected_on_exact_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('feed.posts'), [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
            ],
        ]);

        $this->assertSame([['id' => 1]], $page['props']['feed']['posts']);
        $this->assertSame(['feed.posts'], $page['mergeProps']);
    }

    public function test_nested_merge_metadata_is_collected_when_parent_is_requested(): void
    {
        $page = $this->makePage($this->makePartialRequest('feed'), [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
            ],
        ]);

        $this->assertSame([['id' => 1]], $page['props']['feed']['posts']);
        $this->assertSame(['feed.posts'], $page['mergeProps']);
    }

    public function test_nested_merge_prop_metadata_is_suppressed_by_reset_header(): void
    {
        $request = $this->makePartialRequest('feed.posts');
        $request->headers->add(['X-Inertia-Reset' => 'feed.posts']);

        $page = $this->makePage($request, [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
            ],
        ]);

        $this->assertSame([['id' => 1]], $page['props']['feed']['posts']);
        $this->assertArrayNotHasKey('mergeProps', $page);
    }

    public function test_nested_once_prop_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'config' => [
                'locale' => Inertia::once(fn () => 'en'),
            ],
        ]);

        $this->assertSame(['config.locale' => ['prop' => 'config.locale', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_nested_once_prop_with_custom_key_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'config' => [
                'locale' => Inertia::once(fn () => 'en')->as('app-locale'),
            ],
        ]);

        $this->assertSame(['app-locale' => ['prop' => 'config.locale', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_nested_once_prop_is_excluded_when_already_loaded(): void
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia' => 'true']);
        $request->headers->add(['X-Inertia-Except-Once-Props' => 'config.locale']);

        $page = $this->makePage($request, [
            'config' => [
                'locale' => Inertia::once(fn () => 'en'),
                'timezone' => 'UTC',
            ],
        ]);

        $this->assertSame('UTC', $page['props']['config']['timezone']);
        $this->assertArrayNotHasKey('locale', $page['props']['config']);
        $this->assertSame(['config.locale' => ['prop' => 'config.locale', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_nested_once_metadata_is_collected_on_exact_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('config.locale'), [
            'config' => [
                'locale' => Inertia::once(fn () => 'en'),
            ],
        ]);

        $this->assertSame('en', $page['props']['config']['locale']);
        $this->assertSame(['config.locale' => ['prop' => 'config.locale', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_nested_once_metadata_is_collected_when_parent_is_requested(): void
    {
        $page = $this->makePage($this->makePartialRequest('config'), [
            'config' => [
                'locale' => Inertia::once(fn () => 'en'),
            ],
        ]);

        $this->assertSame('en', $page['props']['config']['locale']);
        $this->assertSame(['config.locale' => ['prop' => 'config.locale', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_nested_scroll_prop_metadata_is_collected(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => new ScrollProp(
                    ['data' => [['id' => 1]]],
                    'data',
                    $this->makeScrollMetadata(),
                ),
            ],
        ]);

        $this->assertSame([
            'feed.posts' => [
                'pageName' => 'page',
                'previousPage' => null,
                'nextPage' => 2,
                'currentPage' => 1,
                'reset' => false,
            ],
        ], $page['scrollProps']);
    }

    public function test_nested_deferred_scroll_prop_is_excluded_from_initial_load(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => (new ScrollProp(
                    ['data' => [['id' => 1]]],
                    'data',
                    $this->makeScrollMetadata(),
                ))->defer(),
            ],
        ]);

        $this->assertArrayNotHasKey('posts', $page['props']['feed'] ?? []);
        $this->assertSame(['default' => ['feed.posts']], $page['deferredProps']);
    }

    public function test_nested_scroll_prop_is_included_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('feed.posts'), [
            'feed' => [
                'posts' => new ScrollProp(
                    ['data' => [['id' => 1]]],
                    'data',
                    $this->makeScrollMetadata(),
                ),
            ],
        ]);

        $this->assertSame(['data' => [['id' => 1]]], $page['props']['feed']['posts']);
        $this->assertSame([
            'feed.posts' => [
                'pageName' => 'page',
                'previousPage' => null,
                'nextPage' => 2,
                'currentPage' => 1,
                'reset' => false,
            ],
        ], $page['scrollProps']);
    }

    public function test_nested_scroll_prop_reset_flag_is_set_by_reset_header(): void
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia-Reset' => 'feed.posts']);

        $page = $this->makePage($request, [
            'feed' => [
                'posts' => new ScrollProp(
                    ['data' => [['id' => 1]]],
                    'data',
                    $this->makeScrollMetadata(),
                ),
            ],
        ]);

        $this->assertTrue($page['scrollProps']['feed.posts']['reset']);
    }

    public function test_nested_defer_once_prop_suppresses_deferred_metadata_when_already_loaded(): void
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia-Except-Once-Props' => 'feed.posts']);

        $page = $this->makePage($request, [
            'feed' => [
                'posts' => (Inertia::defer(fn () => []))->once(),
            ],
        ]);

        $this->assertArrayNotHasKey('deferredProps', $page);
    }

    public function test_nested_defer_once_prop_includes_deferred_metadata_on_first_load(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'feed' => [
                'posts' => (Inertia::defer(fn () => []))->once(),
            ],
        ]);

        $this->assertSame(['default' => ['feed.posts']], $page['deferredProps']);
        $this->assertSame(['feed.posts' => ['prop' => 'feed.posts', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_nested_props_on_non_partial_inertia_request_behave_like_initial_load(): void
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia' => 'true']);

        $page = $this->makePage($request, [
            'dashboard' => [
                'stats' => 'visible',
                'feed' => new MergeProp([['id' => 1]]),
                'notifications' => Inertia::defer(fn () => []),
                'settings' => Inertia::optional(fn () => []),
            ],
        ]);

        $this->assertSame('visible', $page['props']['dashboard']['stats']);
        $this->assertSame([['id' => 1]], $page['props']['dashboard']['feed']);
        $this->assertArrayNotHasKey('notifications', $page['props']['dashboard']);
        $this->assertArrayNotHasKey('settings', $page['props']['dashboard']);
        $this->assertSame(['dashboard.feed'], $page['mergeProps']);
        $this->assertSame(['default' => ['dashboard.notifications']], $page['deferredProps']);
    }

    public function test_except_header_suppresses_nested_merge_metadata(): void
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia' => 'true']);
        $request->headers->add(['X-Inertia-Partial-Component' => 'TestComponent']);
        $request->headers->add(['X-Inertia-Partial-Data' => 'feed.posts,feed.comments']);
        $request->headers->add(['X-Inertia-Partial-Except' => 'feed.posts']);

        $page = $this->makePage($request, [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
                'comments' => new MergeProp([['id' => 2]]),
            ],
        ]);

        $this->assertArrayNotHasKey('posts', $page['props']['feed']);
        $this->assertSame([['id' => 2]], $page['props']['feed']['comments']);
        $this->assertSame(['feed.comments'], $page['mergeProps']);
    }

    public function test_except_header_for_parent_suppresses_all_nested_metadata(): void
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia' => 'true']);
        $request->headers->add(['X-Inertia-Partial-Component' => 'TestComponent']);
        $request->headers->add(['X-Inertia-Partial-Data' => 'feed,other']);
        $request->headers->add(['X-Inertia-Partial-Except' => 'feed']);

        $page = $this->makePage($request, [
            'feed' => [
                'posts' => new MergeProp([['id' => 1]]),
            ],
            'other' => 'value',
        ]);

        $this->assertArrayNotHasKey('feed', $page['props']);
        $this->assertSame('value', $page['props']['other']);
        $this->assertArrayNotHasKey('mergeProps', $page);
    }

    public function test_deeply_nested_defer_prop_is_excluded_with_metadata(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'app' => [
                'auth' => [
                    'notifications' => Inertia::defer(fn () => [], 'alerts'),
                ],
            ],
        ]);

        $this->assertArrayNotHasKey('notifications', $page['props']['app']['auth']);
        $this->assertSame(['alerts' => ['app.auth.notifications']], $page['deferredProps']);
    }

    public function test_deeply_nested_merge_prop_metadata_uses_full_path(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'app' => [
                'feed' => [
                    'posts' => new MergeProp([['id' => 1]]),
                ],
            ],
        ]);

        $this->assertSame(['app.feed.posts'], $page['mergeProps']);
    }

    public function test_deeply_nested_optional_prop_is_included_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('app.auth.permissions'), [
            'app' => [
                'auth' => [
                    'permissions' => Inertia::optional(fn () => ['admin']),
                ],
            ],
        ]);

        $this->assertSame(['admin'], $page['props']['app']['auth']['permissions']);
    }

    public function test_multiple_nested_prop_types_are_handled_together(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'dashboard' => [
                'stats' => 'visible',
                'feed' => new MergeProp([['id' => 1]]),
                'notifications' => Inertia::defer(fn () => []),
                'settings' => Inertia::optional(fn () => []),
                'locale' => Inertia::once(fn () => 'en'),
            ],
        ]);

        $this->assertSame('visible', $page['props']['dashboard']['stats']);
        $this->assertSame([['id' => 1]], $page['props']['dashboard']['feed']);
        $this->assertSame('en', $page['props']['dashboard']['locale']);
        $this->assertArrayNotHasKey('notifications', $page['props']['dashboard']);
        $this->assertArrayNotHasKey('settings', $page['props']['dashboard']);
        $this->assertSame(['dashboard.feed'], $page['mergeProps']);
        $this->assertSame(['default' => ['dashboard.notifications']], $page['deferredProps']);
        $this->assertSame(['dashboard.locale' => ['prop' => 'dashboard.locale', 'expiresAt' => null]], $page['onceProps']);
    }

    public function test_deferred_props_at_mixed_depths_collect_correct_metadata(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'foo' => Inertia::defer(fn () => 'bar'),
            'nested' => [
                'a' => 'b',
                'c' => Inertia::defer(fn () => 'd'),
            ],
        ]);

        $this->assertSame('b', $page['props']['nested']['a']);
        $this->assertArrayNotHasKey('foo', $page['props']);
        $this->assertArrayNotHasKey('c', $page['props']['nested']);
        $this->assertSame(['default' => ['foo', 'nested.c']], $page['deferredProps']);
    }

    public function test_deferred_props_at_mixed_depths_resolve_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('foo,nested.c'), [
            'foo' => Inertia::defer(fn () => 'bar'),
            'nested' => [
                'a' => 'b',
                'c' => Inertia::defer(fn () => 'd'),
            ],
        ]);

        $this->assertSame('bar', $page['props']['foo']);
        $this->assertSame('d', $page['props']['nested']['c']);
        $this->assertArrayNotHasKey('a', $page['props']['nested']);
        $this->assertArrayNotHasKey('deferredProps', $page);
    }

    public function test_dot_notation_prop_merges_into_existing_nested_structure(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'user' => [
                    'name' => 'Jonathan Reinink',
                    'email' => 'jonathan@example.com',
                ],
            ],
            'auth.user.permissions' => fn () => ['edit-posts', 'delete-posts'],
        ]);

        $this->assertSame('Jonathan Reinink', $page['props']['auth']['user']['name']);
        $this->assertSame('jonathan@example.com', $page['props']['auth']['user']['email']);
        $this->assertSame(['edit-posts', 'delete-posts'], $page['props']['auth']['user']['permissions']);
        $this->assertArrayNotHasKey('auth.user.permissions', $page['props']);
    }

    public function test_dot_notation_prop_merges_when_parent_is_a_closure(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => fn () => [
                'user' => [
                    'name' => 'Jonathan Reinink',
                    'email' => 'jonathan@example.com',
                ],
            ],
            'auth.user.permissions' => fn () => ['edit-posts', 'delete-posts'],
        ]);

        $this->assertSame('Jonathan Reinink', $page['props']['auth']['user']['name']);
        $this->assertSame('jonathan@example.com', $page['props']['auth']['user']['email']);
        $this->assertSame(['edit-posts', 'delete-posts'], $page['props']['auth']['user']['permissions']);
    }

    public function test_dot_notation_optional_prop_is_excluded_from_initial_load(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'auth' => [
                'user' => [
                    'name' => 'Jonathan Reinink',
                    'email' => 'jonathan@example.com',
                ],
            ],
            'auth.user.permissions' => Inertia::optional(fn () => ['edit-posts', 'delete-posts']),
        ]);

        $this->assertSame('Jonathan Reinink', $page['props']['auth']['user']['name']);
        $this->assertSame('jonathan@example.com', $page['props']['auth']['user']['email']);
        $this->assertArrayNotHasKey('permissions', $page['props']['auth']['user']);
        $this->assertArrayNotHasKey('auth.user.permissions', $page['props']);
    }

    public function test_dot_notation_optional_prop_is_included_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('auth.user.permissions'), [
            'auth' => [
                'user' => [
                    'name' => 'Jonathan Reinink',
                    'email' => 'jonathan@example.com',
                ],
            ],
            'auth.user.permissions' => Inertia::optional(fn () => ['edit-posts', 'delete-posts']),
        ]);

        $this->assertSame(['edit-posts', 'delete-posts'], $page['props']['auth']['user']['permissions']);
        $this->assertArrayNotHasKey('auth.user.permissions', $page['props']);
    }

    public function test_optional_props_inside_indexed_arrays_are_resolved_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('foos'), [
            'foos' => [
                [
                    'name' => 'First',
                    'bar' => Inertia::optional(fn () => 'expensive-data-1'),
                ],
                [
                    'name' => 'Second',
                    'bar' => Inertia::optional(fn () => 'expensive-data-2'),
                ],
            ],
        ]);

        $this->assertSame('First', $page['props']['foos'][0]['name']);
        $this->assertSame('expensive-data-1', $page['props']['foos'][0]['bar']);
        $this->assertSame('Second', $page['props']['foos'][1]['name']);
        $this->assertSame('expensive-data-2', $page['props']['foos'][1]['bar']);
    }

    public function test_optional_props_inside_indexed_arrays_are_excluded_from_initial_load(): void
    {
        $resolved = false;

        $page = $this->makePage(Request::create('/'), [
            'foos' => [
                [
                    'name' => 'First',
                    'bar' => Inertia::optional(function () use (&$resolved) {
                        $resolved = true;

                        return 'expensive-data';
                    }),
                ],
            ],
        ]);

        $this->assertSame('First', $page['props']['foos'][0]['name']);
        $this->assertArrayNotHasKey('bar', $page['props']['foos'][0]);
        $this->assertFalse($resolved, 'OptionalProp closure should not be resolved on initial load');
    }

    public function test_deferred_props_inside_closure_are_excluded_from_initial_load(): void
    {
        $notificationsResolved = false;
        $rolesResolved = false;

        $page = $this->makePage(Request::create('/'), [
            'auth' => fn () => [
                'user' => [
                    'name' => 'Jonathan Reinink',
                    'email' => 'jonathan@example.com',
                ],
                'notifications' => Inertia::defer(function () use (&$notificationsResolved) {
                    $notificationsResolved = true;

                    return ['You have a new follower'];
                }),
                'roles' => Inertia::defer(function () use (&$rolesResolved) {
                    $rolesResolved = true;

                    return ['admin'];
                }),
            ],
        ]);

        $this->assertSame('Jonathan Reinink', $page['props']['auth']['user']['name']);
        $this->assertArrayNotHasKey('notifications', $page['props']['auth']);
        $this->assertArrayNotHasKey('roles', $page['props']['auth']);
        $this->assertSame(['default' => ['auth.notifications', 'auth.roles']], $page['deferredProps']);
        $this->assertFalse($notificationsResolved, 'DeferProp closure should not be resolved on initial load'); // @phpstan-ignore method.impossibleType
        $this->assertFalse($rolesResolved, 'DeferProp closure should not be resolved on initial load'); // @phpstan-ignore method.impossibleType
    }

    public function test_deferred_props_inside_closure_are_resolved_on_partial_request(): void
    {
        $page = $this->makePage($this->makePartialRequest('auth.notifications,auth.roles'), [
            'auth' => fn () => [
                'user' => [
                    'name' => 'Jonathan Reinink',
                    'email' => 'jonathan@example.com',
                ],
                'notifications' => Inertia::defer(fn () => ['You have a new follower']),
                'roles' => Inertia::defer(fn () => ['admin']),
            ],
        ]);

        $this->assertSame(['You have a new follower'], $page['props']['auth']['notifications']);
        $this->assertSame(['admin'], $page['props']['auth']['roles']);
    }

    public function test_arrays_matching_callable_syntax_are_not_invoked(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'job' => [
                'name' => 'Import',
                'fields' => ['Context', 'comment'],
            ],
        ]);

        $this->assertSame(['Context', 'comment'], $page['props']['job']['fields']);
    }

    public function test_recorder_is_not_invoked_while_resolving_props_when_devtools_is_disabled(): void
    {
        config()->set('inertia.devtools.enabled', false);

        $spy = new class extends RequestRecorder
        {
            public int $calls = 0;

            public function propResolved(string $path, mixed $prop): void
            {
                $this->calls++;
            }

            public function propRescued(string $path, mixed $prop): void
            {
                $this->calls++;
            }
        };

        $this->app->instance(RequestRecorder::class, $spy);

        $this->makePage(Request::create('/'), [
            'auth' => fn () => ['user' => 'Jane'],
            'team' => 'Acme',
        ]);

        $this->assertSame(0, $spy->calls);
    }

    public function test_recorder_is_invoked_while_resolving_props_when_devtools_is_enabled(): void
    {
        config()->set('inertia.devtools.enabled', true);

        $spy = new class extends RequestRecorder
        {
            public int $calls = 0;

            public function propResolved(string $path, mixed $prop): void
            {
                $this->calls++;
            }

            public function propRescued(string $path, mixed $prop): void
            {
                $this->calls++;
            }
        };

        $this->app->instance(RequestRecorder::class, $spy);

        $this->makePage(Request::create('/'), [
            'auth' => fn () => ['user' => 'Jane'],
            'team' => 'Acme',
        ]);

        $this->assertGreaterThan(0, $spy->calls);
    }

    public function test_it_descends_into_json_serializable_props(): void
    {
        $dto = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return ['nested' => ['name' => 'John']];
            }
        };

        $page = $this->makePage(Request::create('/'), ['dto' => $dto]);

        $this->assertSame(['nested' => ['name' => 'John']], $page['props']['dto']);
    }

    public function test_prop_types_nested_in_json_serializable_props_are_resolved(): void
    {
        $props = fn () => [
            'dto' => new class implements JsonSerializable
            {
                public function jsonSerialize(): mixed
                {
                    return ['thing' => Inertia::defer(fn () => 'deferred value'), 'plain' => 1];
                }
            },
        ];

        $page = $this->makePage(Request::create('/'), $props());

        $this->assertSame(['plain' => 1], $page['props']['dto']);
        $this->assertSame(['default' => ['dto.thing']], $page['deferredProps']);

        $request = Request::create('/');
        $request->headers->add(['X-Inertia' => 'true']);
        $request->headers->add(['X-Inertia-Partial-Component' => 'TestComponent']);
        $request->headers->add(['X-Inertia-Partial-Data' => 'dto.thing']);

        $page = $this->makePage($request, $props());

        $this->assertSame('deferred value', $page['props']['dto']['thing']);
    }

    public function test_big_integers_inside_plain_objects_are_wrapped_when_enabled(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'object' => (object) ['id' => 900719925474099988],
            'dto' => new class implements JsonSerializable
            {
                public function jsonSerialize(): mixed
                {
                    return ['id' => 900719925474099988];
                }
            },
        ], preserveBigIntegers: true);

        $this->assertSame(['$bigint' => '900719925474099988'], $page['props']['object']->id);
        $this->assertSame(['$bigint' => '900719925474099988'], $page['props']['dto']['id']);
    }

    public function test_big_integers_inside_arbitrary_objects_are_wrapped_when_enabled(): void
    {
        $money = new class
        {
            public int $cents = 900719925474099988;
        };

        $page = $this->makePage(Request::create('/'), [
            'money' => $money,
            'nested' => ['money' => $money],
            'wrapped' => (object) ['money' => $money],
            'collection' => collect(['id' => 900719925474099988]),
        ], preserveBigIntegers: true);

        $marker = ['$bigint' => '900719925474099988'];

        $this->assertSame($marker, $page['props']['money']->cents);
        $this->assertSame($marker, $page['props']['nested']['money']->cents);
        $this->assertSame($marker, $page['props']['wrapped']->money->cents);
        $this->assertSame($marker, $page['props']['collection']['id']);
    }

    public function test_self_referencing_objects_do_not_recurse_forever(): void
    {
        $cyclic = new stdClass;
        $cyclic->id = 900719925474099988;
        $cyclic->self = $cyclic;

        $page = $this->makePage(Request::create('/'), ['cyclic' => $cyclic], preserveBigIntegers: true);

        $this->assertSame(['$bigint' => '900719925474099988'], $page['props']['cyclic']->id);
    }

    public function test_an_object_shared_by_two_props_is_wrapped_in_both(): void
    {
        $shared = (object) ['id' => 900719925474099988];

        $page = $this->makePage(Request::create('/'), ['first' => $shared, 'second' => $shared], preserveBigIntegers: true);

        $marker = ['$bigint' => '900719925474099988'];

        $this->assertSame($marker, $page['props']['first']->id);
        $this->assertSame($marker, $page['props']['second']->id);
    }

    public function test_internal_objects_keep_the_shape_json_encode_gives_them(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'when' => ['at' => new DateTimeImmutable('2020-01-01T00:00:00Z')],
            'extended' => new class('2020-01-01T00:00:00Z') extends DateTimeImmutable {},
            'bag' => new class(['name' => 'John']) extends ArrayObject {},
        ], preserveBigIntegers: true);

        // Walking its properties would flatten it to an empty object.
        $this->assertSame(
            '{"at":{"date":"2020-01-01 00:00:00.000000","timezone_type":2,"timezone":"Z"}}',
            json_encode($page['props']['when'])
        );
        $this->assertSame(
            '{"date":"2020-01-01 00:00:00.000000","timezone_type":2,"timezone":"Z"}',
            json_encode($page['props']['extended'])
        );
        $this->assertSame('{"name":"John"}', json_encode($page['props']['bag']));
    }

    public function test_pure_enums_are_left_for_json_encode_to_reject(): void
    {
        $page = $this->makePage(Request::create('/'), ['status' => UnitEnum::Index], preserveBigIntegers: true);

        // Walking its properties would invent a JSON representation it does not have.
        $this->assertSame(UnitEnum::Index, $page['props']['status']);
    }

    public function test_big_integers_inside_numerically_keyed_objects_are_wrapped_without_changing_the_shape(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'list' => (object) ['0' => 900719925474099988, '1' => -900719925474099988],
            'empty' => new stdClass,
        ], preserveBigIntegers: true);

        $this->assertInstanceOf(stdClass::class, $page['props']['list']);
        $this->assertSame(
            '{"0":{"$bigint":"900719925474099988"},"1":{"$bigint":"-900719925474099988"}}',
            json_encode($page['props']['list'])
        );
        $this->assertSame('{}', json_encode($page['props']['empty']));
    }

    public function test_big_integers_are_wrapped_when_enabled(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'safe' => 42,
            'boundary' => 9007199254740991,
            'negativeBoundary' => -9007199254740991,
            'big' => 900719925474099988,
            'negative' => -900719925474099988,
            'nested' => ['deep' => [900719925474099988, 2]],
        ], preserveBigIntegers: true);

        $this->assertSame(42, $page['props']['safe']);
        $this->assertSame(9007199254740991, $page['props']['boundary']);
        $this->assertSame(-9007199254740991, $page['props']['negativeBoundary']);
        $this->assertSame(['$bigint' => '900719925474099988'], $page['props']['big']);
        $this->assertSame(['$bigint' => '-900719925474099988'], $page['props']['negative']);
        $this->assertSame(['$bigint' => '900719925474099988'], $page['props']['nested']['deep'][0]);
        $this->assertSame(2, $page['props']['nested']['deep'][1]);
    }

    public function test_big_integers_are_not_wrapped_when_disabled(): void
    {
        $page = $this->makePage(Request::create('/'), [
            'big' => 900719925474099988,
        ]);

        $this->assertSame(900719925474099988, $page['props']['big']);
    }

    /**
     * Resolve the given props through the Inertia response and return the page data.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    protected function makePage(Request $request, array $props, bool $preserveBigIntegers = false): array
    {
        $response = new Response('TestComponent', [], $props, 'app', '123', preserveBigIntegers: $preserveBigIntegers);
        $response = $response->toResponse($request);

        if ($response instanceof JsonResponse) {
            return $response->getData(true);
        }

        /** @var BaseResponse $response */
        $view = $response->getOriginalContent();

        return $view->getData()['page'];
    }

    /**
     * Create a partial Inertia request for the given props.
     */
    protected function makePartialRequest(string $only): Request
    {
        $request = Request::create('/');
        $request->headers->add(['X-Inertia' => 'true']);
        $request->headers->add(['X-Inertia-Partial-Component' => 'TestComponent']);
        $request->headers->add(['X-Inertia-Partial-Data' => $only]);

        return $request;
    }

    /**
     * Create a scroll metadata provider for testing.
     */
    protected function makeScrollMetadata(): ProvidesScrollMetadata
    {
        return new class implements ProvidesScrollMetadata
        {
            public function getPageName(): string
            {
                return 'page';
            }

            public function getPreviousPage(): ?int
            {
                return null;
            }

            public function getNextPage(): int
            {
                return 2;
            }

            public function getCurrentPage(): int
            {
                return 1;
            }
        };
    }
}
