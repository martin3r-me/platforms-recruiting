<?php

namespace Platform\Recruiting\Support;

use Illuminate\Support\Collection;

/**
 * „Elternteil“ fuer die Vererbung der Extra-Felder: der Core fragt jedes Element
 * von extraFieldParents() nur nach getExtraFieldDefinitions(). Die Ausschreibung
 * selbst taugt dafuer nicht — welche ihrer Fragen gelten, haengt vom Bewerber ab
 * (siehe PostingQuestions::fuerBewerber).
 */
final class PostingQuestionParent
{
    public function __construct(private Collection $fragen) {}

    public function getExtraFieldDefinitions(): Collection
    {
        return $this->fragen;
    }
}
