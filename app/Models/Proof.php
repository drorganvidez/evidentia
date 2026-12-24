<?php

namespace App\Models;

use App\Enums\ProofKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Proof extends Model
{
    protected $table = 'proofs';

    protected $fillable = [
        'evidence_id',
        'file_id',
    ];

    /**
     * Get the evidence associated with this proof.
     */
    public function evidence()
    {
        return $this->belongsTo(Evidence::class);
    }

    /**
     * Get the file attached to this proof.
     */
    public function file()
    {
        return $this->belongsTo(File::class);
    }

    /**
     * Proofs the student uploaded: those of the current version of each own evidence, drafts included and the bin
     * left out (as in the copy of Mis evidencias). Evidences where the student is only a coauthor are not theirs.
     */
    public function scopeOfStudent(Builder $query, User $user): Builder
    {
        return $query->whereHas('evidence', fn (Builder $evidence) => $evidence
            ->where('user_id', $user->id)
            ->where('last', true)
            ->where('status', '!=', 'BIN'));
    }

    /** Proofs whose file is of the kind; Other is every extension no kind lists. */
    public function scopeOfKind(Builder $query, ProofKind $kind): Builder
    {
        return $query->whereHas('file', function (Builder $file) use ($kind) {
            $type = $file->getQuery()->getGrammar()->wrap($file->qualifyColumn('type'));
            $extensions = $kind === ProofKind::Other ? ProofKind::knownExtensions() : $kind->extensions();
            $placeholders = implode(', ', array_fill(0, count($extensions), '?'));

            if ($kind === ProofKind::Other) {
                // a file without extension is Other too: lower(null) not in (...) is null, not true
                $file->where(fn (Builder $other) => $other->whereRaw("lower({$type}) not in ({$placeholders})", $extensions)->orWhereNull('type'));
            } else {
                $file->whereRaw("lower({$type}) in ({$placeholders})", $extensions);
            }
        });
    }

    /** Orders the proofs by the kind of their file, in the order of ProofKind (images first, Other last). */
    public function scopeOrderByKind(Builder $query, string $dir = 'asc'): Builder
    {
        $grammar = $query->getQuery()->getGrammar();
        $type = $grammar->wrap('files.type');
        $cases = [];
        $bindings = [];
        foreach (ProofKind::cases() as $position => $kind) {
            if ($kind->extensions() !== []) {
                $cases[] = "when lower({$type}) in (".implode(', ', array_fill(0, count($kind->extensions()), '?')).") then {$position}";
                array_push($bindings, ...$kind->extensions());
            }
        }
        $other = count(ProofKind::cases()) - 1;
        $dir = strtolower($dir) === 'desc' ? 'desc' : 'asc';

        return $query->orderByRaw(
            '(select case '.implode(' ', $cases)." else {$other} end from ".$grammar->wrap('files')
                .' where '.$grammar->wrap('files.id').' = '.$grammar->wrap($query->qualifyColumn('file_id')).") {$dir}",
            $bindings,
        );
    }

    /** Bytes the proofs of the query take, each file counted once even if two proofs share it. */
    public static function space(Builder $proofs): int
    {
        return (int) File::query()->whereIn('id', $proofs->clone()->select('file_id'))->sum('size');
    }

    /**
     * Check the integrity of the associated file.
     */
    public function integrity(): bool
    {
        return $this->file->stamp === \Stamp::get_stamp_file($this->file);
    }
}
