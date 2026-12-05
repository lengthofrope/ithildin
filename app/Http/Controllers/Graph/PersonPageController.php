<?php

namespace App\Http\Controllers\Graph;

use App\Graph\PersonFacts;
use App\Http\Controllers\Controller;
use App\Permissions\Validity;
use App\Realms\ActiveRealmResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows one person with the facts that hold now, on a date or in a period.
 */
class PersonPageController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param PersonFacts $facts reads the facts the user may see
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly PersonFacts $facts,
    ) {
    }

    /**
     * Show the person; 404 when the user may not see them.
     */
    public function show(Request $request, string $node): View
    {
        $data = $request->validate([
            'on' => ['nullable', 'date'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
        ]);

        $realm = $this->resolver->resolve($request->user());
        abort_if($realm === null, 404);

        $page = $this->facts->for($request->user(), $realm, $node, $this->validity($data));
        abort_if($page === null, 404);

        return view('graph.person', [
            'realm' => $realm,
            'person' => $page['person'],
            'facts' => $page['facts'],
            'on' => $data['on'] ?? null,
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
        ]);
    }

    /**
     * The period asked for: the whole day of `on`, the days from `from` to `to` inclusive, or now.
     *
     * @param array<string, mixed> $data the validated query
     */
    private function validity(array $data): Validity
    {
        if (! empty($data['from']) && ! empty($data['to'])) {
            return Validity::between(CarbonImmutable::parse($data['from'])->startOfDay(), CarbonImmutable::parse($data['to'])->addDay()->startOfDay());
        }

        if (! empty($data['on'])) {
            $day = CarbonImmutable::parse($data['on'])->startOfDay();

            return Validity::between($day, $day->addDay());
        }

        return Validity::now();
    }
}
