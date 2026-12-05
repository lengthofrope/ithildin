<?php

namespace App\Http\Controllers\Admin;

use App\Enrichment\EnrichmentChangeRefused;
use App\Enrichment\EnrichmentRemoval;
use App\Enrichment\EnrichmentStatus;
use App\Graph\Neo4jConnection;
use App\Http\Controllers\Controller;
use App\Models\Enrichment;
use App\Models\Realm;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin › Enrichment: realm admins and global admins see what enrichment did per entity of the active realm and retry, remove or enrich again.
 */
class EnrichmentController extends Controller
{
    use ResolvesManagedRealm;

    /**
     * @param EnrichmentRemoval $removal removes and re-queues enrichments and enforces who may
     * @param ActiveRealmResolver $resolver the active realm of the admin
     * @param RealmAccess $access the rule for who may manage which realm
     * @param Neo4jConnection $connection reads the names of the enriched entities
     */
    public function __construct(
        private readonly EnrichmentRemoval $removal,
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * Show the counts per status and the enrichments of the active realm, newest first.
     *
     * @throws AuthorizationException when the user may not manage the active realm
     */
    public function index(Request $request): View
    {
        $realm = $this->managedRealm($request, $this->resolver);
        $this->authorize($request, $realm);

        $enrichments = Enrichment::query()->where('realm_id', $realm->id)->orderByDesc('updated_at')->orderByDesc('id')->get();

        return view('admin.enrichment.index', [
            'realm' => $realm,
            'enrichments' => $enrichments,
            'counts' => $enrichments->countBy(fn (Enrichment $enrichment) => $enrichment->status->value),
            'names' => $this->names($realm, $enrichments->pluck('node_id')->all()),
            'statuses' => EnrichmentStatus::cases(),
        ]);
    }

    /**
     * Queue a failed, not found or skipped enrichment again.
     *
     * @throws AuthorizationException when the enrichment is not of the active realm or the user may not manage that realm
     * @throws ValidationException when the enrichment cannot be queued from its status
     */
    public function retry(Request $request, Enrichment $enrichment): RedirectResponse
    {
        return $this->requeue($request, $enrichment, 'retried');
    }

    /**
     * Queue a removed enrichment again.
     *
     * @throws AuthorizationException when the enrichment is not of the active realm or the user may not manage that realm
     * @throws ValidationException when the enrichment cannot be queued from its status
     */
    public function reenrich(Request $request, Enrichment $enrichment): RedirectResponse
    {
        return $this->requeue($request, $enrichment, 'reenriched');
    }

    /**
     * Ask for confirmation before the enrichment is taken off the graph.
     *
     * @throws AuthorizationException when the enrichment is not of the active realm or the user may not manage that realm
     */
    public function confirmRemove(Request $request, Enrichment $enrichment): View
    {
        $this->authorizeEnrichment($request, $enrichment);

        return view('admin.enrichment.confirm-remove', [
            'enrichment' => $enrichment,
            'name' => $this->names($enrichment->realm, [$enrichment->node_id])[$enrichment->node_id] ?? $enrichment->node_id,
        ]);
    }

    /**
     * Remove the enrichment: its edges leave the graph and nothing queues it again until someone enriches it again.
     *
     * @throws AuthorizationException when the enrichment is not of the active realm or the user may not manage that realm
     * @throws ValidationException when the enrichment's job is running
     */
    public function destroy(Request $request, Enrichment $enrichment): RedirectResponse
    {
        $this->authorizeEnrichment($request, $enrichment);

        try {
            $this->removal->remove($request->user(), $enrichment);
        } catch (EnrichmentChangeRefused $refused) {
            throw ValidationException::withMessages(['enrichment' => __($refused->getMessage())]);
        }

        return redirect()->route('admin.enrichment.index')->with('status', 'removed');
    }

    /**
     * Re-queue the enrichment and go back to the list.
     *
     * @throws AuthorizationException when the enrichment is not of the active realm or the user may not manage that realm
     * @throws ValidationException when the enrichment cannot be queued from its status
     */
    private function requeue(Request $request, Enrichment $enrichment, string $status): RedirectResponse
    {
        $this->authorizeEnrichment($request, $enrichment);

        try {
            $this->removal->reenrich($request->user(), $enrichment);
        } catch (EnrichmentChangeRefused $refused) {
            throw ValidationException::withMessages(['enrichment' => __($refused->getMessage())]);
        }

        return redirect()->route('admin.enrichment.index')->with('status', $status);
    }

    /**
     * Require that the enrichment belongs to the active realm and that the user may manage that realm.
     *
     * @throws AuthorizationException when it does not or the user may not
     */
    private function authorizeEnrichment(Request $request, Enrichment $enrichment): void
    {
        if ($enrichment->realm_id !== $this->managedRealm($request, $this->resolver)->id) {
            throw new AuthorizationException('Switch to the realm of this enrichment first.');
        }

        $this->authorize($request, $enrichment->realm);
    }

    /**
     * Require that the user may manage the realm.
     *
     * @throws AuthorizationException when the user may not
     */
    private function authorize(Request $request, Realm $realm): void
    {
        if (! $this->access->mayManageMembers($request->user(), $realm)) {
            throw new AuthorizationException('Only realm admins and global admins may see enrichment.');
        }
    }

    /**
     * The names of the nodes in the realm by node id, read from each node's naming property (a work's title, any other entity's name); ids without a node are left out.
     *
     * @param array<int, string> $nodeIds
     * @return array<string, string>
     */
    private function names(Realm $realm, array $nodeIds): array
    {
        if ($nodeIds === []) {
            return [];
        }

        $names = [];
        $rows = $this->connection->client()->run('MATCH (n {realm_id: $realmId}) WHERE n.id IN $ids RETURN n.id AS id, coalesce(n.name, n.title) AS name', ['realmId' => $realm->id, 'ids' => array_values(array_unique($nodeIds))]);

        foreach ($rows as $row) {
            $names[(string) $row->get('id')] = (string) $row->get('name');
        }

        return $names;
    }
}
