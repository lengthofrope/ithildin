<?php

namespace App\View\Composers;

use App\Extraction\ReviewQueue;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\View\View;

/**
 * Builds the grouped main navigation (realm, admin and account) with only the items the signed-in user may open.
 */
class NavigationComposer
{
    private const ICON_PEOPLE = '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/>';

    private const ICON_GRAPH = '<circle cx="6" cy="6" r="3"/><circle cx="18" cy="8" r="3"/><circle cx="12" cy="19" r="3"/><path d="m8.5 7 6.5 .8M7.5 8.5l3 8M16.5 10.5l-3 6.5"/>';

    private const ICON_DATABASE = '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>';

    /**
     * @param Guard $auth the current authentication guard
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may manage which realm
     * @param ReviewQueue $queue the extractions the user may review
     */
    public function __construct(
        private readonly Guard $auth,
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ReviewQueue $queue,
    ) {
    }

    /**
     * Bind the `navigation` groups: `realm` (empty without a realm), `admin` (empty without admin rights) and `account` (empty for guests).
     */
    public function compose(View $view): void
    {
        $user = $this->auth->user();
        $realm = $user === null ? null : $this->resolver->resolve($user);

        $view->with('navigation', [
            'realm' => $realm === null ? [] : $this->realmItems($user, $realm),
            'admin' => $user === null ? [] : $this->adminItems($user, $realm),
            'account' => $user === null ? [] : $this->accountItems(),
        ]);
    }

    /**
     * The items for working in the active realm; Import only for users who may write in it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function realmItems(User $user, Realm $realm): array
    {
        $items = [
            $this->item('Home', 'home', '<path d="M12 20h9"/><path d="M16.4 3.6a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>', tab: 'Capture'),
            $this->item('Review', 'review.index', '<path d="M18 6 7 17l-5-5"/><path d="m22 10-7.5 7.5L13 16"/>', 'review.*', tab: 'Review', badge: $this->queue->count($user, $realm)),
            $this->item('Ask', 'ask.show', '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>', 'ask.*', tab: 'Ask'),
        ];

        if ($this->access->mayWrite($user, $realm)) {
            $items[] = $this->item('Import', 'imports.index', '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>', 'imports.*', tab: 'Import');
        }

        $items[] = $this->item('People and facts', 'graph.people', self::ICON_PEOPLE, 'graph.*');
        $items[] = $this->item('Graph', 'explore.show', self::ICON_GRAPH, 'explore.*');

        return $items;
    }

    /**
     * The admin items: members and merge candidates for realm admins, the rest for global admins only.
     *
     * @return array<int, array<string, mixed>>
     */
    private function adminItems(User $user, ?Realm $realm): array
    {
        $items = [];

        if ($realm !== null && $this->access->mayManageMembers($user, $realm)) {
            $items[] = $this->item('Users and roles', 'admin.users.index', self::ICON_PEOPLE, 'admin.users.*');
            $items[] = $this->item('Merge candidates', 'admin.merge-candidates.index', '<circle cx="18" cy="18" r="3"/><circle cx="6" cy="6" r="3"/><path d="M6 21V9a9 9 0 0 0 9 9"/>', 'admin.merge-candidates.*');
            $items[] = $this->item('Enrichment', 'admin.enrichment.index', '<path d="m12 3 1.9 5.8L20 10l-6.1 1.2L12 17l-1.9-5.8L4 10l6.1-1.2Z"/>', 'admin.enrichment.index');
        }

        if ($user->is_global_admin) {
            $items[] = $this->item('Realms', 'admin.realms.index', self::ICON_DATABASE, 'admin.realms.*');
            $items[] = $this->item('Realm links', 'admin.realm-links.index', '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>', 'admin.realm-links.*');
            $items[] = $this->item('Ontology', 'admin.ontology.index', '<path d="M12 3 2 8l10 5 10-5Z"/><path d="m2 13 10 5 10-5"/>', 'admin.ontology.*');
            $items[] = $this->item('Model providers', 'admin.models.show', '<rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><path d="M9 1v3M15 1v3M9 20v3M15 20v3M1 9h3M1 15h3M20 9h3M20 15h3"/>', ['admin.models.*', 'admin.providers.*']);
            $items[] = $this->item('Graph console', 'admin.graph.show', '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>', 'admin.graph.*');
        }

        return $items;
    }

    /**
     * The items every signed-in user has.
     *
     * @return array<int, array<string, mixed>>
     */
    private function accountItems(): array
    {
        return [
            $this->item('Security', 'account.security.show', '<path d="M20 13c0 5-3.5 7.5-7.7 8.9a1 1 0 0 1-.6 0C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.2-2.7a1.2 1.2 0 0 1 1.6 0C14.5 3.8 17 5 19 5a1 1 0 0 1 1 1Z"/>', ['account.security.*', 'account.totp.*', 'account.recovery-codes.*', 'account.webauthn.*', 'account.trusted-devices.*']),
            $this->item('Data', 'account.data.show', self::ICON_DATABASE, 'account.data.*'),
        ];
    }

    /**
     * One navigation item; `tab` is the label on the phone bar, or null when the item is not a phone tab.
     *
     * @param string|array<int, string>|null $match route name patterns that mark the item as current, the route itself by default
     * @return array<string, mixed>
     */
    private function item(string $label, string $route, string $icon, string|array|null $match = null, ?string $tab = null, int $badge = 0): array
    {
        return [
            'label' => __($label),
            'route' => $route,
            'match' => $match ?? $route,
            'icon' => $icon,
            'tab' => $tab !== null,
            'tab_label' => $tab === null ? null : __($tab),
            'badge' => $badge,
        ];
    }
}
