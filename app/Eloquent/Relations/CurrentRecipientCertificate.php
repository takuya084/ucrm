<?php
namespace App\Eloquent\Relations;

use App\Services\RecipientCertificateSelection;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Select decrypted logical dates only after parent/eager child IDs have scoped the query. */
class CurrentRecipientCertificate extends HasOne
{
    private function includeSelectionColumns(): void
    {
        if($this->query->getQuery()->columns!==null){
            $this->query->addSelect(['recipient_certificates.id','recipient_certificates.child_id',
                'recipient_certificates.status','recipient_certificates.valid_from','recipient_certificates.valid_to']);
        }
    }

    public function getResults()
    {
        if($this->getParentKey()===null)return $this->getDefaultFor($this->parent);
        $this->includeSelectionColumns();
        return RecipientCertificateSelection::current($this->query->get())??$this->getDefaultFor($this->parent);
    }

    public function getEager()
    {
        $this->includeSelectionColumns();
        $rows=parent::getEager()->groupBy('child_id')->map(fn($group)=>RecipientCertificateSelection::current($group))->filter()->values();
        return $this->related->newCollection($rows->all());
    }
}
