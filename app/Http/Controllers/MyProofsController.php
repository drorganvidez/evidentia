<?php

namespace App\Http\Controllers;

use App\Enums\ProofKind;
use App\Http\Controllers\Concerns\PaginatesLists;
use App\Http\Middleware\CheckRoles;
use App\Models\Proof;
use App\Support\ListPage;
use App\Support\ListSort;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Mis pruebas: every file the signed-in person uploaded to the current version of their evidences, with its kind,
 * size and evidence, filtered by kind, searched, ordered and in pages, and the space all of them take.
 */
class MyProofsController extends Controller
{
    use PaginatesLists;

    public const KIND = 'tipo';

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(CheckRoles::class.':PRESIDENT,COORDINATOR,REGISTER_COORDINATOR,SECRETARY,STUDENT');
    }

    public function index(Request $request): View
    {
        $user = Auth::user();
        $sort = ListSort::from($request, [
            'name' => 'file.name',
            // by kind (images, documents...), then by extension inside a kind
            'kind' => [fn (Builder $query, string $dir) => $query->orderByKind($dir), 'file.type'],
            'size' => ListSort::desc('file.size'),
            'evidence' => 'evidence.title',
            'created' => ListSort::desc('created_at'),
        ], 'created');
        $kind = ProofKind::fromSlug($request->query(self::KIND));

        // the tabs count the search over every kind; the list shows the kind asked
        $searched = $this->searchList(Proof::ofStudent($user), $request, ['file.name', 'evidence.title']);
        $counts = collect(ProofKind::cases())
            ->mapWithKeys(fn (ProofKind $case) => [$case->value => $searched->clone()->ofKind($case)->count()]);
        $proofs = $kind === null ? $searched : $searched->clone()->ofKind($kind);

        $all = Proof::ofStudent($user);

        return view('proof.mine', [
            'proofs' => $this->paginateList($sort->apply($proofs->clone()->with(['file', 'evidence'])), $request),
            'sort' => $sort,
            'kind' => $kind,
            'tabs' => $this->tabs($kind, $counts->sum(), $counts->all()),
            'space' => Proof::space($all),
            'files' => $all->count(),
            'listed' => Proof::space($proofs),
            'term' => ListPage::term($request),
        ]);
    }

    /**
     * Todas and one tab per kind that has files (the asked one always, so that an empty filter can be left).
     *
     * @param  array<string, int>  $counts
     * @return list<array{label: string, href: string, count: int, current: bool}>
     */
    private function tabs(?ProofKind $kind, int $total, array $counts): array
    {
        $tabs = [['label' => 'Todas', 'href' => ListPage::url([self::KIND => null]), 'count' => $total, 'current' => $kind === null]];
        foreach (ProofKind::cases() as $case) {
            if ($counts[$case->value] > 0 || $case === $kind) {
                $tabs[] = [
                    'label' => $case->plural(),
                    'href' => ListPage::url([self::KIND => $case->slug()]),
                    'count' => $counts[$case->value],
                    'current' => $case === $kind,
                ];
            }
        }

        return $tabs;
    }
}
