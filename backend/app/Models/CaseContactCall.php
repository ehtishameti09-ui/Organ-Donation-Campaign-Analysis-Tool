<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One phone call staff made to a patient whose match was approved. */
class CaseContactCall extends Model
{
    public const OUTCOMES = ['answered', 'no_answer'];

    protected $fillable = ['case_approval_id', 'called_by', 'outcome', 'note'];

    public function approval(): BelongsTo { return $this->belongsTo(CaseApproval::class, 'case_approval_id'); }
    public function caller(): BelongsTo   { return $this->belongsTo(User::class, 'called_by'); }
}
