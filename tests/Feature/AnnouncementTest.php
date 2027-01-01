<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Superadmin\Resources\AnnouncementResource;
use App\Filament\Superadmin\Resources\AnnouncementResource\Pages\CreateAnnouncement;
use App\Filament\Superadmin\Resources\AnnouncementResource\Pages\EditAnnouncement;
use App\Filament\Superadmin\Resources\AnnouncementResource\Pages\ListAnnouncements;
use App\Filament\Widgets\AnnouncementsWidget;
use App\Models\Announcement;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Annonces : écrites dans /system, lues en haut du tableau de bord des boutiques.
 */
beforeEach(function () {
    $this->travelTo('2027-01-05 09:00:00');
    $make = fn (string $name) => Company::create(['name' => $name, 'slug' => Str::slug($name), 'currency' => 'XOF', 'is_active' => true]);
    [$this->shop, $this->other] = [$make('Boutique Un'), $make('Boutique Deux')];

    $member = function (string $name, Company $company): User {
        $user = User::factory()->create(['name' => $name]);
        $company->users()->attach($user->id);
        $role = Role::withoutGlobalScopes()->where('company_id', $company->id)->where('slug', 'admin')->sole();
        $user->roles()->attach($role->id, ['company_id' => $company->id]);

        return $user->fresh();
    };
    [$this->awa, $this->koffi] = [$member('Awa', $this->shop), $member('Koffi', $this->other)];
    $this->boss = User::factory()->create();
    $this->boss->forceFill(['is_super_admin' => true])->save();
    $this->boss = $this->boss->fresh();

    $this->banner = function (User $user, Company $company) {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        return Livewire::test(AnnouncementsWidget::class);
    };
    $this->system = function (): void {
        $this->actingAs($this->boss);
        Filament::setTenant(null);
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));
    };
    $this->announce = fn (array $data = []) => Announcement::create($data + ['title' => 'Coupure prévue', 'style' => 'info', 'starts_on' => '2027-01-05']);
    $this->wishes = Announcement::where('style', 'fete')->sole();
});

it('souhaite la bonne année à chacun, avec son nom et celui de sa boutique', function () {
    ($this->banner)($this->awa, $this->shop)->assertSee('Heureuse année 2027, Awa !')->assertSee('souhaite à Boutique Un une année')->assertDontSee('{nom}');
    ($this->banner)($this->koffi, $this->other)->assertSee('Heureuse année 2027, Koffi !')->assertSee('Boutique Deux');
});

it('paraît sur la vraie page du tableau de bord', function () {
    $this->actingAs($this->awa)->get(Dashboard::getUrl(panel: 'admin', tenant: $this->shop))->assertOk()->assertSee('Heureuse année 2027, Awa !');
});

it('ne lance les confettis qu’à la première ouverture', function () {
    ($this->banner)($this->awa, $this->shop)->assertSet('party', true)->assertSeeHtml('x-init');
    ($this->banner)($this->awa, $this->shop)->assertSet('party', false)->assertSee('Heureuse année')->assertDontSeeHtml('x-init');
    ($this->banner)($this->koffi, $this->other)->assertSet('party', true);
});

it('ne lance pas de confettis pour une simple information', function () {
    $this->wishes->delete();
    ($this->announce)();
    ($this->banner)($this->awa, $this->shop)->assertSee('Coupure prévue')->assertSet('party', false);
});

it('se ferme pour de bon, et seulement pour la personne qui clique', function () {
    ($this->banner)($this->awa, $this->shop)->call('close', $this->wishes->id)->assertDontSee('Heureuse année');
    ($this->banner)($this->awa, $this->shop)->assertDontSee('Heureuse année');
    ($this->banner)($this->koffi, $this->other)->assertSee('Heureuse année');
});

it('respecte les dates à l’heure du Bénin, dernier jour compris', function (string $utc, bool $visible) {
    $this->travelTo($utc);
    $page = ($this->banner)($this->awa, $this->shop);
    $visible ? $page->assertSee('Heureuse année') : $page->assertDontSee('Heureuse année');
})->with([
    'veille au soir' => ['2026-12-31 22:59:00', false],
    'minuit au Bénin' => ['2026-12-31 23:00:00', true],
    'dernier soir' => ['2027-01-10 22:59:00', true],
    'le lendemain' => ['2027-01-10 23:00:00', false],
]);

it('garde pour une seule entreprise ce qui lui est destiné', function () {
    $private = ($this->announce)(['title' => 'Rappel privé', 'company_id' => $this->shop->id]);
    ($this->banner)($this->awa, $this->shop)->assertSee('Rappel privé');
    ($this->banner)($this->koffi, $this->other)->assertDontSee('Rappel privé')->call('close', $private->id);
    expect(DB::table('announcement_reads')->where(['announcement_id' => $private->id, 'user_id' => $this->koffi->id])->exists())->toBeFalse();
});

it('affiche le texte tel quel, sans exécuter de code', function () {
    ($this->announce)(['title' => '<script>alert(1)</script>', 'message' => '<b>gras</b>']);
    ($this->banner)($this->awa, $this->shop)->assertDontSeeHtml('<script>alert(1)</script>')->assertDontSeeHtml('<b>gras</b>');
});

it('crée une annonce depuis /system, et la montre aux boutiques', function () {
    ($this->system)();
    Livewire::test(CreateAnnouncement::class)
        ->fillForm(['title' => 'Bonne fête {nom}', 'message' => 'De la part de FRECORP', 'style' => 'fete', 'starts_on' => '2027-01-05', 'ends_on' => '2027-01-06'])
        ->assertSee('Bonne fête Awa')
        ->call('create')->assertHasNoFormErrors();
    ($this->banner)($this->koffi, $this->other)->assertSee('Bonne fête Koffi');
});

it('refuse un dernier jour avant le premier', function () {
    ($this->system)();
    Livewire::test(CreateAnnouncement::class)
        ->fillForm(['title' => 'Test', 'style' => 'info', 'starts_on' => '2027-01-05', 'ends_on' => '2027-01-04'])
        ->call('create')->assertHasFormErrors(['ends_on']);
});

it('modifie, arrête et supprime une annonce', function () {
    ($this->system)();
    Livewire::test(EditAnnouncement::class, ['record' => $this->wishes->id])->fillForm(['title' => 'Meilleurs vœux'])->call('save')->assertHasNoFormErrors();
    expect($this->wishes->fresh())->title->toBe('Meilleurs vœux')->ends_on->toDateString()->toBe('2027-01-10');

    Livewire::test(ListAnnouncements::class)->assertSee('En ligne')->call('updateTableColumnState', 'is_active', (string) $this->wishes->id, false)->assertSee('Arrêtée');
    ($this->banner)($this->awa, $this->shop)->assertDontSee('Meilleurs vœux');

    ($this->system)();
    Livewire::test(ListAnnouncements::class)->callTableAction('delete', $this->wishes);
    expect(Announcement::count())->toBe(0);
});

it('annonce l’état de chaque annonce', function () {
    expect($this->wishes->status())->toBe('En ligne')
        ->and(($this->announce)(['starts_on' => '2027-01-06'])->status())->toBe('Programmée')
        ->and(($this->announce)(['starts_on' => '2027-01-01', 'ends_on' => '2027-01-04'])->status())->toBe('Terminée');
});

it('réserve la page Annonces au super administrateur', function () {
    $url = AnnouncementResource::getUrl('index', panel: 'superadmin');
    $this->actingAs($this->awa)->get($url)->assertForbidden();
    $this->actingAs($this->boss)->get($url)->assertOk()->assertSee('Heureuse année 2027');
});
