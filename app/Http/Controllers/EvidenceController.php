<?php

namespace App\Http\Controllers;

use App\Enums\ActivityAction;
use App\Enums\ActivityFlag;
use App\Exceptions\ProofNotStored;
use App\Facades\Activity;
use App\Http\Controllers\Concerns\PaginatesLists;
use App\Http\Middleware\CheckRoles;
use App\Models\ActivityLog;
use App\Models\Committee;
use App\Models\Evidence;
use App\Models\File;
use App\Models\Proof;
use App\Models\User;
use App\Models\WorkSession;
use App\Rules\CheckHoursAndMinutes;
use App\Rules\MaxCharacters;
use App\Rules\MinCharacters;
use App\Support\Changes;
use App\Support\EvidenceArchive;
use App\Support\ListPage;
use App\Support\ListSort;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EvidenceController extends Controller
{
    use PaginatesLists;

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(CheckRoles::class.':PRESIDENT,COORDINATOR,REGISTER_COORDINATOR,SECRETARY,STUDENT');
    }

    public function view($id)
    {
        $evidence = Evidence::find($id);

        return view('evidence.view', [
            'evidence' => $evidence,
            'coauthorLeft' => self::coauthorLeftHistory($evidence),
            'randomized' => Evidence::randomized(),
        ]);
    }

    /** Coauthor leave entries shown in the detail history timeline. */
    public static function coauthorLeftHistory(Evidence $evidence): Collection
    {
        return ActivityLog::query()
            ->about($evidence)
            ->where('action', ActivityAction::EvidenceCoauthorLeft->value)
            ->with('user')
            ->orderBy('id')
            ->get();
    }

    /**
     * Copy of the own evidences, drafts included, with their proofs.
     */
    public function archive(): BinaryFileResponse
    {
        $user = Auth::user();
        [$path, $count] = EvidenceArchive::build(Evidence::query()->where('user_id', $user->id)->where('status', '!=', 'BIN'));
        DB::transaction(fn () => Activity::record(ActivityAction::ExportArchive, $user, $user, details: ['evidences' => $count]));

        return response()->download($path, 'mis-evidencias-'.now()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }

    public function list(Request $request)
    {
        $sort = ListSort::from($request, [
            'title' => 'title',
            'committee' => 'committee.name',
            'hours' => 'hours',
            'status' => ListSort::rank('status', ['DRAFT', 'PENDING', 'ACCEPTED', 'REJECTED']),
            'created' => ListSort::desc('created_at'),
        ], 'created');

        // la búsqueda, el número y las horas cuentan todas las evidencias, no solo las de la página
        $evidences = $this->searchList(Evidence::where(['user_id' => Auth::id(), 'last' => true]), $request, ['title', 'committee.name']);
        $hours = (float) $evidences->clone()->sum('hours');

        return view('evidence.list', [
            'evidences' => $this->paginateList($sort->apply($evidences->with(['committee', 'reasonRejection'])), $request),
            'hours' => $hours,
            'coauthored' => Auth::user()->coauthoredEvidences()->where('last', true)->where('status', '!=', 'DRAFT')
                ->with(['committee', 'user'])->latest('evidences.created_at')->get(),
            'term' => ListPage::term($request),
            'sort' => $sort,
            'randomized' => Evidence::randomized(),
        ]);
    }

    /****************************************************************************
     * CREATE AN EVIDENCE
     ****************************************************************************/

    public function create(Request $request)
    {

        $committees = Committee::all();

        return view('evidence.createandedit', ['route_draft' => route('evidence.draft'),
            'route_publish' => route('evidence.publish'),
            'committees' => $committees,
            'students' => $this->coauthor_options(),
            'prefill' => $this->prefillFromSessions($request)]);
    }

    /**
     * Title and duration of the work sessions of the stopwatch chosen with ?sessions[]=id. Only the sessions of the
     * signed-in person count: the ids of other people are ignored as if they did not exist. Totals above 99 h 59 min
     * are capped to the form limit with a warning flag.
     *
     * @return array{title: string, hours: int, minutes: int, total_seconds: int, total_minutes: int, exceeded_limit: bool, original_hours: int, original_minutes: int, max_hours: int, max_minutes: int}|null
     */
    private function prefillFromSessions(Request $request): ?array
    {
        $ids = collect((array) $request->input('sessions', []))
            ->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return null;
        }

        $sessions = WorkSession::query()
            ->where('user_id', Auth::id())
            ->where('status', WorkSession::STATUS_STOPPED)
            ->whereIn('id', $ids->all())
            ->orderBy('stopped_at')
            ->orderBy('id')
            ->get();

        return $sessions->isEmpty() ? null : WorkSession::prefillForEvidence($sessions);
    }

    public function draft(Request $request)
    {
        return $this->new($request, 'DRAFT');
    }

    public function publish(Request $request)
    {
        return $this->new($request, $this->published_status());
    }

    // nadie valida las evidencias de los presidentes: se aceptan al publicarlas
    private function published_status(): string
    {
        return Auth::user()->hasRole('PRESIDENT') ? 'ACCEPTED' : 'PENDING';
    }

    private function new($request, $status)
    {

        try {
            DB::transaction(function () use ($request, $status) {
                $evidence = $this->new_evidence($request, $status);

                $files = $this->save_files($request, $evidence);

                Activity::record(
                    $status === 'DRAFT' ? ActivityAction::EvidenceCreated : ActivityAction::EvidencePublished,
                    $evidence,
                    details: [
                        'status' => $status, 'hours' => (float) $evidence->hours, 'committee_id' => (int) $evidence->committee_id,
                        'files' => $files, 'version' => 1,
                    ] + $this->coauthor_details($evidence) + $this->automatic($status),
                    flags: $this->overlap($status),
                );
            });
        } catch (ProofNotStored) {
            return $this->proof_not_stored();
        }

        // ya no necesitamos la carpeta temporal, la eliminamos
        Storage::deleteDirectory($this->temporary_folder($request));

        return redirect()->route('evidence.list')->with('success', 'Evidencia creada con éxito.');

    }

    private function new_evidence($request, $status)
    {

        $request->validate([
            'title' => 'required|min:5|max:255',
            'hours' => ['required_without:minutes', 'nullable', 'numeric', 'sometimes', 'max:99', new CheckHoursAndMinutes($request->input('minutes'))],
            'minutes' => ['required_without:hours', 'nullable', 'numeric', 'sometimes', 'max:60', new CheckHoursAndMinutes($request->input('hours'))],
            'description' => ['required', new MinCharacters(10), new MaxCharacters(20000)],
            'committee' => 'required|exists:committees,id',
            'coauthors' => 'nullable|array|max:20',
            'coauthors.*' => ['integer', 'distinct', Rule::in($this->coauthor_ids())],
        ], [], ['coauthors' => 'coautores', 'coauthors.*' => 'coautor']);

        // datos necesarios para crear evidencias
        $user = Auth::user();
        $minutes = $request->input('minutes');

        // creación de una nueva evidencia
        $evidence = Evidence::create([
            'title' => $request->input('title'),
            'description' => $request->input('description'),
            'hours' => $request->input('hours') + floor(($minutes * 100) / 60) / 100,
            'status' => $status,
            'user_id' => $user->id,
            'committee_id' => $request->input('committee'),
        ]);

        // cómputo del sello
        $evidence = \Stamp::compute_evidence($evidence);
        $evidence->save();

        // cada versión guarda sus coautores, así el historial conserva quién figuraba en cada una
        $evidence->coauthors()->sync(array_map('intval', (array) $request->input('coauthors', [])));

        return $evidence;
    }

    /** Ids of the coauthors for the log, so that their notices still reach them. */
    private function coauthor_details(Evidence $evidence): array
    {
        $ids = $evidence->coauthors()->pluck('users.id')->map(fn ($id) => (int) $id)->all();

        return $ids === [] ? [] : ['coauthor_ids' => $ids];
    }

    /** Students who may be named as coauthors: every other student. */
    private function coauthor_query()
    {
        return User::query()->whereKeyNot(Auth::id())->whereHas('roles', fn ($query) => $query->where('rol', 'STUDENT'));
    }

    private function coauthor_ids(): array
    {
        return $this->coauthor_query()->pluck('id')->all();
    }

    private function coauthor_options(): array
    {
        return $this->coauthor_query()->orderBy('surname')->orderBy('name')->get(['id', 'name', 'surname', 'username'])
            ->map(fn (User $user) => ['value' => $user->id, 'label' => trim($user->surname.', '.$user->name, ', '), 'hint' => $user->username])
            ->all();
    }

    // mueve las pruebas subidas a la evidencia y devuelve sus nombres
    private function save_files($request, $evidence): array
    {
        $user = Auth::user();
        $files = [];

        foreach (Storage::files($this->temporary_folder($request)) as $filename) {

            $name = pathinfo($filename, PATHINFO_FILENAME);
            $type = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $size = Storage::size($filename);
            $old_directory = $filename;
            $new_directory = 'proofs/'.$user->username.'/evidence_'.$evidence->id.'/'.$name.'.'.$type;

            try {
                // movemos
                Storage::move($old_directory, $new_directory);

                // almacenamos en la BBDD la información del archivo
                $file_entity = File::create([
                    'name' => $name,
                    'type' => $type,
                    'route' => $new_directory,
                    'size' => $size,
                ]);

                // cómputo del sello
                $file_entity = \Stamp::compute_file($file_entity);
                $file_entity->save();

                // almacenamos en la BBDD la información de la prueba de la evidencia
                $proof = Proof::create([
                    'evidence_id' => $evidence->id,
                    'file_id' => $file_entity->id,
                ]);
            } catch (\Exception $e) {
                report($e);

                throw new ProofNotStored('No se pudo guardar la prueba '.$name, previous: $e);
            }

            Activity::record(ActivityAction::ProofUploaded, $evidence, details: ['file' => $name.'.'.$type, 'size' => $size]);
            $files[] = $name.'.'.$type;

        }

        return $files;
    }

    // el presidente no tiene quien revise sus evidencias: se aceptan al enviarlas y queda señalado
    private function automatic(string $status): array
    {
        return $status === 'ACCEPTED' ? ['automatic' => true] : [];
    }

    private function overlap(string $status): array
    {
        return $status === 'ACCEPTED' ? [ActivityFlag::RoleOverlap] : [];
    }

    // título, horas y comité de una versión, para comparar antes y después
    private function snapshot(Evidence $evidence): array
    {
        return [
            'title' => $evidence->title,
            'hours' => (float) $evidence->hours,
            'committee_id' => (int) $evidence->committee_id,
            'committee_name' => $evidence->committee?->name,
            'coauthors' => $evidence->coauthors()->get()->map(fn (User $user) => trim($user->name.' '.$user->surname))->implode(', ') ?: null,
        ];
    }

    // carpeta de las pruebas subidas en esta sesión
    private function temporary_folder($request): string
    {
        return 'tmp/'.Auth::user()->username.'/'.$request->session()->token().'/';
    }

    private function proof_not_stored()
    {
        return back()->withInput()->with('error', 'No se pudo guardar una de las pruebas. Vuelve a intentarlo.');
    }

    private function copy_files_into_temporary_folder($evidence)
    {

        $user = Auth::user();

        $token = session()->token();

        $proofs_folder = 'proofs/'.$user->username.'/evidence_'.$evidence->id;
        $tmp = 'tmp/'.$user->username.'/'.$token;

        foreach (Storage::files($proofs_folder) as $filename) {

            $filename_basename = pathinfo($filename, PATHINFO_BASENAME);

            $old_directory = $proofs_folder.'/'.$filename_basename;
            $new_directory = $tmp.'/'.$filename_basename;

            try {
                // copiamos
                Storage::copy($old_directory, $new_directory);
            } catch (\Exception $e) {

            }

        }

    }

    /****************************************************************************
     * EDIT AN EVIDENCE
     ****************************************************************************/

    public function edit($id)
    {

        $user = Auth::user();

        $token = session()->token();

        $evidence = Evidence::find($id);
        $committees = Committee::all();

        $tmp = 'tmp/'.$user->username.'/'.$token.'/';

        Storage::deleteDirectory($tmp);

        // generamos un nuevo token
        session()->regenerate();

        // copiamos las pruebas a una carpeta temporal para poder trabajar con los mismos
        $this->copy_files_into_temporary_folder($evidence);

        return view('evidence.createandedit', ['evidence' => $evidence,
            'committees' => $committees,
            'students' => $this->coauthor_options(),
            'edit' => true,
            'route_draft' => route('evidence.draft.edit'),
            'route_publish' => route('evidence.publish.edit')]);
    }

    public function draft_edit(Request $request)
    {
        return $this->save($request, 'DRAFT');
    }

    public function publish_edit(Request $request)
    {
        return $this->save($request, $this->published_status());
    }

    private function save($request, $status)
    {

        // evidencia desde la que hemos decidido partir
        $evidence_previous = Evidence::find($request->_id);
        $before = $this->snapshot($evidence_previous);

        try {
            DB::transaction(function () use ($request, $status, $evidence_previous, $before) {
                // creamos la nueva evidencia a partir de la seleccionada para editar
                $evidence_new = $this->new_evidence($request, $status);

                // evidencia cabecera en el flujo de ediciones (la última)
                $evidence_header = $evidence_previous->findHeaderEvidence();
                $evidence_header->last = false;
                $evidence_header->save();

                // apuntamos al final del flujo de ediciones
                $evidence_new->points_to = $evidence_header->id;
                $evidence_new->save();

                // copiamos ahora los archivos de la carpeta temporal a la nueva evidencia
                $files = $this->save_files($request, $evidence_new);

                Activity::record(
                    $status === 'DRAFT' ? ActivityAction::EvidenceEdited : ActivityAction::EvidencePublished,
                    $evidence_new,
                    details: [
                        'status' => $status, 'previous_id' => $evidence_previous->id, 'version' => $evidence_new->versionNumber(),
                        'hours' => (float) $evidence_new->hours, 'files' => $files,
                    ] + $this->coauthor_details($evidence_new) + Changes::between($before, $this->snapshot($evidence_new)) + $this->automatic($status),
                    flags: $this->overlap($status),
                );
            });
        } catch (ProofNotStored) {
            return $this->proof_not_stored();
        }

        // ya no necesitamos la carpeta temporal, la eliminamos
        Storage::deleteDirectory($this->temporary_folder($request));

        if ($status == 'DRAFT') {
            return redirect()->route('evidence.list')->with('success', 'Evidencia editada con éxito.');
        } else {
            return redirect()->route('evidence.list')->with('success', 'Evidencia publicada con éxito.');
        }

    }

    /****************************************************************************
     * REMOVE AN EVIDENCE
     ****************************************************************************/

    public function remove(Request $request)
    {
        $id = $request->_id;
        $evidence = Evidence::find($id);

        // eliminamos recursivamente la evidencia y todas las versiones anteriores, y después sus archivos
        $folders = DB::transaction(function () use ($evidence) {
            // se anota antes de borrar: después ya no se encuentra la primera versión que agrupa el historial
            $this->record_removal($evidence);

            return $this->delete_evidence($evidence);
        });
        foreach ($folders as $folder) {
            Storage::deleteDirectory($folder);
        }

        return redirect()->route('evidence.list')->with('success', 'Evidencia borrada con éxito.');
    }

    // borra las filas de la versión y de las anteriores; devuelve las carpetas que se borran tras el commit
    private function delete_evidence($evidence): array
    {

        $user = Auth::user();

        // por si la evidencia apunta a otra anterior
        $evidence_previous = Evidence::find($evidence->points_to);

        // eliminamos los archivos almacenados
        $this->delete_files($evidence);
        $folders = ['proofs/'.$user->username.'/evidence_'.$evidence->id];
        $evidence->delete();

        if ($evidence_previous != null) {
            $folders = [...$folders, ...$this->delete_evidence($evidence_previous)];
        }

        return $folders;
    }

    private function record_removal(Evidence $evidence): void
    {
        $versions = collect([$evidence])->concat($evidence->previousEvidences())->unique('id');
        $files = [];

        foreach ($versions as $version) {
            foreach ($version->proofs as $proof) {
                $file = $proof->file->name.'.'.$proof->file->type;
                Activity::record(ActivityAction::ProofDeleted, $version, details: ['file' => $file]);
                $files[] = $file;
            }
        }

        Activity::record(
            ActivityAction::EvidenceDeleted,
            $evidence,
            details: ['versions' => $versions->count(), 'files' => $files, 'hours' => (float) $evidence->hours],
            subjectTitle: $evidence->title,
        );
    }

    private function delete_files($evidence)
    {
        foreach ($evidence->proofs as $proof) {
            $proof->file->delete();
        }
    }

    /****************************************************************************
     * REEDIT AN EVIDENCE
     ****************************************************************************/

    public function reedit(Request $request)
    {
        $evidence = Evidence::findOrFail($request->_id);

        // solo una evidencia rechazada (y que siga siendo la última versión) vuelve a borrador
        if ($evidence->status != 'REJECTED' || ! $evidence->last) {
            abort(404);
        }

        DB::transaction(function () use ($evidence) {
            $evidence->status = 'DRAFT';

            $evidence->save();

            Activity::record(ActivityAction::EvidenceReedited, $evidence, details: ['before' => 'REJECTED', 'after' => 'DRAFT']);
        });

        return redirect()->route('evidence.list')->with('success', 'Evidencia reasignada como borrador con éxito.');
    }

    /****************************************************************************
     * LEAVE COAUTHORSHIP
     ****************************************************************************/

    public function leave_coauthorship(Request $request)
    {
        $user = Auth::user();
        $evidence = Evidence::findOrFail($request->_id);

        if (Evidence::randomized() || ! $evidence->last || ! in_array($evidence->status, ['PENDING', 'ACCEPTED'], true) || ! $evidence->hasCoauthor($user)) {
            abort(404);
        }

        DB::transaction(function () use ($evidence, $user) {
            $evidence->coauthors()->detach($user->id);

            Activity::record(
                ActivityAction::EvidenceCoauthorLeft,
                $evidence,
                $evidence->user,
                details: [
                    'status' => $evidence->status,
                    'hours' => (float) $evidence->hours,
                    'version' => $evidence->versionNumber(),
                ],
            );
        });

        return redirect()->route('evidence.list')->with('success', 'Has dejado de figurar como coautor en la evidencia.');
    }
}
