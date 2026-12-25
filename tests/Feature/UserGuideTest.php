<?php

use App\Filament\Pages\UserGuide;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TutorialVideo;
use App\Models\User;
use App\Support\Guide;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Guide d'utilisation : chacun ne voit que ce qu'il peut faire, et chaque
 * tutoriel a ses étapes et ses images.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Boutique Test', 'slug' => 'boutique-test', 'currency' => 'XOF', 'is_active' => true]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->guideFor = function (string $slug, array $permissions = []): array {
        $role = Role::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->company->id, 'slug' => $slug], ['name' => ucfirst($slug)]);
        $role->permissions()->sync(collect($permissions)->map(fn (string $permission) => Permission::firstOrCreate(
            ['slug' => $permission], ['name' => $permission, 'module' => str($permission)->before('.'), 'action' => str($permission)->after('.')],
        )->id));
        $user = User::factory()->create(['name' => 'Awa Test']);
        $this->company->users()->syncWithoutDetaching([$user->id]);
        $user->roles()->attach($role->id, ['company_id' => $this->company->id]);
        $user = $user->fresh();
        $this->actingAs($user);
        Filament::setTenant($this->company->fresh());

        return (new Guide($user))->toArray();
    };
});

it('a des étapes et des images pour chaque tutoriel, sans texte ni image en trop', function () {
    $content = require resource_path('guide/content.php');
    $steps = json_decode(file_get_contents(resource_path('guide/steps.json')), true);
    $topics = collect($content['sections'])->flatMap(fn (array $section) => $section['topics']);

    expect($topics->keys()->sort()->values()->all())->toBe(collect($steps)->keys()->sort()->values()->all());

    $images = collect($steps)->flatten(1)->pluck('image');
    $files = collect(glob(public_path('images/guide/*')))->map(fn (string $file) => basename($file));
    expect($images->diff($files)->all())->toBe([])->and($files->diff($images)->all())->toBe([]);

    $linked = collect($content['paths'])->pluck('topics')->merge(collect($content['problems'])->pluck('topics'))->flatten()->merge($content['popular']);
    expect($linked->diff($topics->keys())->all())->toBe([]);
});

it('montre tout à l’administrateur, avec les parcours de son équipe', function () {
    $guide = ($this->guideFor)('admin');
    $content = require resource_path('guide/content.php');

    expect(array_keys($guide['sections']))->toBe(array_keys($content['sections']))
        ->and(count($guide['topics']))->toBe(collect($content['sections'])->sum(fn (array $section) => count($section['topics'])))
        ->and(array_column($guide['paths'], 'id'))->toBe(['gerant', 'caissier', 'vendeur', 'magasinier', 'tontinier']);

    foreach ($guide['topics'] as $topic) {
        expect($topic['id'] === 'connexion' || str_contains((string) $topic['url'], '/admin/boutique-test/'))->toBeTrue($topic['id']);
    }
});

it('ne montre au caissier que ce qu’il peut faire', function () {
    $guide = ($this->guideFor)('caissier', ['pos.access', 'products.view']);

    expect($guide['topics'])->toHaveKeys(['connexion', 'caisse_ouvrir', 'caisse_vente', 'caisse_fermer', 'etiquettes'])
        ->not->toHaveKeys(['produit'])->not->toHaveKeys(['produit_modif'])->not->toHaveKeys(['roles'])->not->toHaveKeys(['utilisateur'])
        ->not->toHaveKeys(['entreprise'])->not->toHaveKeys(['depense'])->not->toHaveKeys(['rapports'])->not->toHaveKeys(['achat'])->not->toHaveKeys(['retrait'])
        ->and(array_column($guide['paths'], 'id'))->toBe(['caissier']);

    foreach ($guide['problems'] as $problem) {
        expect(array_diff($problem['topics'], array_keys($guide['topics'])))->toBe([]);
    }
});

it('ne montre au tontinier que la tontine', function () {
    $guide = ($this->guideFor)('tontinier', ['tontine.collect']);

    expect($guide['topics'])->toHaveKeys(['depot', 'epargnants', 'releve', 'tontinier'])
        ->not->toHaveKeys(['retrait'])->not->toHaveKeys(['correction'])->not->toHaveKeys(['zone'])->not->toHaveKeys(['vente'])->not->toHaveKeys(['stock_ajuster'])
        ->and($guide['topics']['depot']['url'])->toContain('/savers')
        ->and(array_column($guide['paths'], 'id'))->toBe(['tontinier']);
});

it('cache les tutoriels d’un module désactivé', function () {
    $this->company->update(['settings' => ['modules' => ['pos' => false]]]);
    $guide = ($this->guideFor)('admin');

    expect($guide['topics'])->not->toHaveKeys(['caisse_vente']);
});

it('affiche la page avec les vidéos actives dans leur rubrique', function () {
    TutorialVideo::create(['title' => 'Vidéo dépenses', 'video_url' => 'https://youtu.be/abcdefghijk', 'section' => 'expenses', 'is_active' => true]);
    TutorialVideo::create(['title' => 'Vidéo cachée', 'video_url' => 'https://youtu.be/abcdefghijk', 'section' => 'pos', 'is_active' => false]);
    $guide = ($this->guideFor)('admin');

    expect(array_column($guide['sections']['argent']['videos'], 'title'))->toBe(['Vidéo dépenses'])
        ->and($guide['sections']['caisse']['videos'])->toBe([]);

    Livewire::test(UserGuide::class)->assertOk()->assertSee('Que voulez-vous faire ?')->assertSee('Bonjour Awa');
    $this->get(UserGuide::getUrl())->assertOk()->assertSee('userGuide(', false);
});
