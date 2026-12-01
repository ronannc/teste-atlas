<?php

namespace App\Services\Organizer;

use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use App\Models\User;
use App\Services\User\AnonymizeUserService;

class DestroyOrganizerService
{
    public function __construct(private readonly AnonymizeUserService $anonymize) {}

    /**
     * Remove o organizador por anonimização + soft delete.
     *
     * Bloqueia enquanto ele tiver evento em aberto (`starts_at` no futuro). Eventos que já aconteceram
     * não bloqueiam: ficam preservados como histórico.
     *
     * @throws BusinessRuleException
     */
    public function execute(User $organizer): void
    {
        $hasOpenEvents = Event::query()
            ->where('organizer_id', $organizer->getKey())
            ->where('starts_at', '>', now())
            ->exists();

        if ($hasOpenEvents) {
            throw new BusinessRuleException(
                'Este organizador tem eventos em aberto e não pode ser removido.'
            );
        }

        $this->anonymize->execute($organizer);
    }
}
