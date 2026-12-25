<?php

namespace App\Support;

use App\Models\TutorialVideo;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Resource;

/**
 * Guide d'utilisation : ne montre à chacun que ce qu'il peut faire.
 * Contenu dans resources/guide (content.php et steps.json).
 */
class Guide
{
    /** @var array<string, bool> */
    protected array $access = [];

    public function __construct(protected User $user)
    {
    }

    /** Données affichées par la page, réduites aux droits de la personne. */
    public function toArray(): array
    {
        $content = require resource_path('guide/content.php');
        $steps = json_decode(file_get_contents(resource_path('guide/steps.json')), true);
        $version = filemtime(resource_path('guide/steps.json'));
        $videos = TutorialVideo::active()->ordered()->get()->filter->video_id;

        $sections = $topics = [];
        foreach ($content['sections'] as $id => $section) {
            $ids = [];
            foreach ($section['topics'] as $key => $topic) {
                $page = $this->accessiblePage($topic);
                if ($page === false) {
                    continue;
                }
                $ids[] = $key;
                $topics[$key] = [
                    'id' => $key, 'section' => $id, 'title' => $topic['title'], 'intro' => $topic['intro'],
                    'tip' => $topic['tip'] ?? null, 'words' => $topic['words'] ?? '', 'url' => $this->url($page),
                    'steps' => array_map(
                        fn (array $step) => ['image' => asset('images/guide/' . $step['image']) . '?v=' . $version] + $step,
                        $steps[$key],
                    ),
                ];
            }

            if ($ids !== []) {
                $sections[$id] = [
                    'id' => $id, 'title' => $section['title'], 'subtitle' => $section['subtitle'], 'color' => $section['color'],
                    'icon' => svg($section['icon'])->toHtml(), 'topics' => $ids,
                    'videos' => $videos->whereIn('section', $section['videos'])->map(fn (TutorialVideo $video) => [
                        'id' => $video->id, 'title' => $video->title, 'description' => $video->description,
                        'embed' => $video->embed_url, 'image' => $video->thumbnail, 'duration' => $video->formatted_duration,
                    ])->values()->all(),
                ];
            }
        }

        $visible = fn (array $ids): array => array_values(array_filter($ids, fn (string $id) => isset($topics[$id])));

        return [
            'sections' => $sections,
            'topics' => $topics,
            'paths' => $this->paths($content['paths'], $visible),
            'popular' => array_slice($visible($content['popular']), 0, 5),
            'problems' => collect($content['problems'])
                ->map(fn (array $problem) => ['topics' => $visible($problem['topics']), 'always' => $problem['topics'] === []] + $problem)
                ->filter(fn (array $problem) => $problem['always'] || $problem['topics'] !== [])->values()->all(),
            'words' => $content['words'],
        ];
    }

    /** Parcours utiles à la personne, le sien en premier. */
    protected function paths(array $paths, callable $visible): array
    {
        $own = $this->ownPath();
        $list = [];
        foreach ($paths as $id => $path) {
            $ids = $visible($path['topics']);
            if (count($ids) >= 3) {
                $list[] = ['id' => $id, 'label' => $path['label'], 'topics' => $ids];
            }
        }
        usort($list, fn (array $a, array $b) => ($b['id'] === $own) <=> ($a['id'] === $own));

        // Seuls les responsables ont besoin des parcours des autres, pour former leur équipe
        return $own === 'gerant' ? $list : array_slice($list, 0, 1);
    }

    protected function ownPath(): string
    {
        return match (true) {
            $this->isAdmin(), $this->user->isManager() => 'gerant',
            $this->user->isTontinier() => 'tontinier',
            $this->user->hasRole('vendeur'), $this->user->hasRole('seller') => 'vendeur',
            $this->user->isTillStaff() => 'caissier',
            $this->user->hasRole('magasinier'), $this->user->hasRole('warehouse') => 'magasinier',
            default => '',
        };
    }

    protected function isAdmin(): bool
    {
        return $this->user->is_super_admin || $this->user->isAdmin();
    }

    /** Page du tutoriel ; null s'il n'en a pas, false si la personne ne peut pas s'en servir. */
    protected function accessiblePage(array $topic): string|null|false
    {
        $need = $topic['need'] ?? null;
        $allowed = match ($need) {
            'admin' => $this->isAdmin(),
            'collect' => Tontine::canCollect($this->user),
            'savings' => Tontine::canManage($this->user),
            'adjust' => Tontine::canAdjust($this->user),
            default => true,
        };
        if (! $allowed) {
            return false;
        }

        foreach ((array) ($topic['page'] ?? []) as $page) {
            if ($page === 'profile' || $this->canOpen($page, in_array($need, ['create', 'edit'], true) ? $need : null)) {
                return $page;
            }
        }

        return isset($topic['page']) ? false : null;
    }

    protected function canOpen(string $page, ?string $need): bool
    {
        return $this->access[$page . '|' . $need] ??= (function () use ($page, $need): bool {
            if (! $page::canAccess() || ! $page::shouldRegisterNavigation()) {
                return false;
            }

            return match (is_subclass_of($page, Resource::class) ? $need : null) {
                'create' => $page::canCreate(),
                'edit' => $page::canEdit($page::getModel()::make()->forceFill(['company_id' => Filament::getTenant()?->getKey()])),
                default => true,
            };
        })();
    }

    protected function url(?string $page): ?string
    {
        return match ($page) {
            null => null,
            'profile' => Filament::getTenantProfileUrl(),
            default => $page::getUrl(),
        };
    }
}
