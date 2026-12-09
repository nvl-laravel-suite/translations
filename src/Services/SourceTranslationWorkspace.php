<?php

declare(strict_types=1);

namespace Nvl\Translations\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Nvl\Support\Auth\CanonicalActorResolver;
use Nvl\Support\Enums\SystemActor;
use Nvl\Translations\Contracts\TranslationsAuthorization;
use Nvl\Translations\Enums\TranslationsAbility;
use Nvl\Translations\Models\TranslationEntry;

/**
 * Authorizes source-code catalog operations with canonical actor resolution.
 *
 * @internal
 */
final readonly class SourceTranslationWorkspace
{
    public function __construct(private TranslationsAuthorization $authorization, private CanonicalActorResolver $actors) {}

    /** Authorize catalog or filesystem access for the given actor and ability. */
    public function authorize(Authenticatable|SystemActor $actor, TranslationsAbility $ability, ?TranslationEntry $entry = null): void
    {
        if ($actor instanceof Authenticatable) {
            if (! $actor instanceof Model) {
                throw new AuthorizationException('Translation actors must be persisted models.');
            }
            $actor = $this->actors->resolve($actor);
        }
        $this->authorization->authorize($ability, $actor, $entry);
    }
}
