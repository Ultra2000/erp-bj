<?php

use App\Filament\Pages\Auth\Login;
use App\Filament\Superadmin\Pages\Backups;
use App\Filament\Superadmin\Pages\FeaturesManagement;
use App\Filament\Superadmin\Resources\CompanyResource\Pages\CreateCompany;
use App\Filament\Superadmin\Resources\CompanyResource\Pages\EditCompany;
use App\Filament\Superadmin\Resources\CompanyResource\Pages\ListCompanies;
use App\Filament\Superadmin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Superadmin\Resources\UserResource\Pages\EditUser;
use App\Filament\Superadmin\Resources\UserResource\Pages\ListUsers;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Zone;
use App\Support\Modules;
use App\Support\Reports;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
 * L'espace /system : entreprises, utilisateurs, modules et sauvegardes.
 */
beforeEach(function () {
    $make = fn (string $name) => Company::create(['name' => $name, 'slug' => Str::slug($name), 'currency' => 'XOF', 'is_active' => true]);
    [$this->shop, $this->other] = [$make('Boutique Un'), $make('Boutique Deux')];

    $this->boss = User::factory()->create(['email' => 'patron@example.test']);
    $this->boss->forceFill(['is_super_admin' => true])->save();
    $this->admin = User::factory()->create(['email' => 'gerant@example.test', 'password' => 'motdepasse-test']);
    $this->join = function (User $user, Company $company): void {
        $company->users()->attach($user->id);
        $role = Role::withoutGlobalScopes()->where('company_id', $company->id)->where('slug', 'admin')->sole();
        $user->roles()->attach($role->id, ['company_id' => $company->id]);
    };
    ($this->join)($this->admin, $this->shop);
    [$this->boss, $this->admin] = [$this->boss->fresh(), $this->admin->fresh()];

    $this->system = function (): void {
        $this->actingAs($this->boss);
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));
    };
    $this->backups = storage_path('app/backups-test');
});

afterEach(fn () => File::deleteDirectory($this->backups));

// ── Sauvegardes ─────────────────────────────────

/** Lance la sauvegarde avec un faux mysqldump qui exécute $script. */
function runBackup(string $folder, string $windows, string $unix): int
{
    File::ensureDirectoryExists($folder);
    $binary = $folder . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'dump.bat' : 'dump.sh');
    File::put($binary, PHP_OS_FAMILY === 'Windows' ? "@echo off\r\n{$windows}\r\n" : "#!/bin/sh\n{$unix}\n");
    chmod($binary, 0755);
    $default = config('database.default');
    config(['database.dump_binary' => $binary, 'database.default' => 'mysql', 'database.connections.mysql.database' => 'boutique']);

    try {
        return Artisan::call('backup:database', ['--path' => $folder]);
    } finally {
        config(['database.default' => $default]);
    }
}

it('n’annonce jamais réussie une sauvegarde ratée, et garde les anciennes', function () {
    File::ensureDirectoryExists($this->backups);
    $old = $this->backups . '/backup-boutique-ancienne.sql.gz';
    File::put($old, str_repeat('x', 500));
    touch($old, now()->subDays(40)->getTimestamp());

    expect(runBackup($this->backups, "echo Access denied 1>&2\r\nexit /b 2", "echo 'Access denied' >&2\nexit 2"))->toBe(1)
        ->and(Artisan::output())->toContain('Access denied')
        ->and(File::glob($this->backups . '/backup-*'))->toBe([$old]);

    // Terminé sans erreur mais sans rien exporter : raté aussi
    expect(runBackup($this->backups, 'exit /b 0', 'exit 0'))->toBe(1)
        ->and(File::glob($this->backups . '/backup-*'))->toBe([$old]);
});

it('crée une sauvegarde lisible puis retire les trop vieilles', function () {
    File::ensureDirectoryExists($this->backups);
    $old = $this->backups . '/backup-boutique-ancienne.sql.gz';
    File::put($old, 'x');
    touch($old, now()->subDays(40)->getTimestamp());

    expect(runBackup($this->backups, 'echo CREATE TABLE ventes', 'echo CREATE TABLE ventes'))->toBe(0);
    $files = File::glob($this->backups . '/backup-*');
    expect($files)->toHaveCount(1)->and(implode('', gzfile($files[0])))->toContain('CREATE TABLE ventes');
});

it('reconnaît une ancienne sauvegarde vide', function () {
    File::ensureDirectoryExists($this->backups);
    File::put($this->backups . '/vide.gz', gzencode(''));
    File::put($this->backups . '/bonne.gz', gzencode(random_bytes(500)));

    expect(Backups::isUsable($this->backups . '/vide.gz'))->toBeFalse()
        ->and(Backups::isUsable($this->backups . '/bonne.gz'))->toBeTrue();
});

// ── Entreprises ─────────────────────────────────

it('garde tous les réglages quand on enregistre la fiche d’une entreprise', function () {
    ($this->system)();
    $settings = ['modules' => ['pos' => true, 'hr' => false, 'tontine' => false], 'autre' => 'gardé'];
    $this->shop->update(['settings' => $settings]);

    Livewire::test(EditCompany::class, ['record' => $this->shop->id])
        ->fillForm(['phone' => '+229 01 00 00 00 00'])->call('save')->assertHasNoFormErrors();

    expect($this->shop->fresh()->settings)->toBe($settings)->and($this->shop->fresh()->phone)->toBe('+229 01 00 00 00 00');
});

it('crée une entreprise avec tous ses modules, à une adresse libre', function () {
    ($this->system)();
    $create = fn (string $slug) => Livewire::test(CreateCompany::class)
        ->fillForm(['name' => 'Boutique Trois', 'slug' => $slug, 'currency' => 'XOF'])->call('create');

    $create('boutique-un')->assertHasFormErrors(['slug' => 'unique']);
    $create('login')->assertHasFormErrors(['slug']);
    $create('boutique trois')->assertHasFormErrors(['slug']);
    $create('boutique-trois')->assertHasNoFormErrors();

    $company = Company::where('slug', 'boutique-trois')->sole();
    foreach (array_keys(Modules::all()) as $module) {
        expect($company->isModuleEnabled($module))->toBeTrue($module);
    }
});

it('propose l’adresse d’après le nom', function () {
    ($this->system)();
    Livewire::test(CreateCompany::class)->set('data.name', 'Chez Awa & Fils')->assertFormSet(['slug' => 'chez-awa-fils']);
});

/** Épargne, zone avec tontinier et dépense : ce que la base n'efface pas d'elle-même. */
function fillCompany(Company $company, User $agent): void
{
    $zone = Zone::create(['company_id' => $company->id, 'name' => 'Nord', 'is_active' => true]);
    $zone->tontiniers()->attach($agent->id);
    Customer::create(['company_id' => $company->id, 'name' => 'Mariam', 'zone_id' => $zone->id])->deposit(5000);
    Supplier::create(['company_id' => $company->id, 'name' => 'Grossiste', 'email' => "grossiste{$company->id}@example.test"]);
    Expense::create(['company_id' => $company->id, 'amount' => 7000, 'spent_at' => now(), 'payment_method' => 'cash']);
}

function rowsOf(int $companyId): array
{
    return collect(Schema::getTables())->pluck('name')
        ->filter(fn (string $table) => Schema::hasColumn($table, 'company_id'))
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->where('company_id', $companyId)->count()])
        ->filter()->all();
}

it('réinitialise aussi l’épargne, les zones et les dépenses, sans toucher aux autres entreprises', function () {
    ($this->system)();
    fillCompany($this->shop, $this->admin);
    fillCompany($this->other, $this->admin);
    $before = rowsOf($this->other->id);

    Livewire::test(ListCompanies::class)
        ->callTableAction('reset_data', $this->shop, ['confirmation' => 'Mauvais nom'])->assertHasTableActionErrors(['confirmation']);
    expect(rowsOf($this->shop->id))->toHaveKeys(['savings_transactions', 'expenses', 'zones', 'customers']);

    Livewire::test(ListCompanies::class)
        ->callTableAction('reset_data', $this->shop, ['confirmation' => 'Boutique Un'])->assertHasNoTableActionErrors();

    expect(rowsOf($this->shop->id))->not->toHaveKeys(['savings_transactions'])->not->toHaveKeys(['expenses'])->not->toHaveKeys(['zones'])
        ->not->toHaveKeys(['customers'])->not->toHaveKeys(['suppliers'])
        ->toHaveKeys(['roles', 'warehouses', 'company_user'])
        ->and(rowsOf($this->other->id))->toBe($before)
        ->and(DB::table('tontinier_zone')->count())->toBe(1);
});

it('ne supprime une entreprise qu’avec son nom, et n’en laisse rien', function () {
    ($this->system)();
    fillCompany($this->shop, $this->admin);
    fillCompany($this->other, $this->admin);
    $before = rowsOf($this->other->id);

    Livewire::test(ListCompanies::class)->callTableAction('delete', $this->shop, ['confirmation' => 'boutique'])->assertHasTableActionErrors(['confirmation']);
    Livewire::test(EditCompany::class, ['record' => $this->shop->id])->callAction('delete', ['confirmation' => ''])->assertHasActionErrors(['confirmation']);
    expect($this->shop->fresh())->not->toBeNull();

    Livewire::test(EditCompany::class, ['record' => $this->shop->id])->callAction('delete', ['confirmation' => 'Boutique Un'])->assertHasNoActionErrors();

    expect($this->shop->fresh())->toBeNull()
        ->and(array_diff_key(rowsOf($this->shop->id), ['audit_logs' => 0]))->toBe([])
        ->and(DB::table('tontinier_zone')->count())->toBe(1)
        ->and(rowsOf($this->other->id))->toBe($before)
        ->and($this->admin->fresh())->not->toBeNull();
});

it('ferme vraiment l’accès d’une entreprise suspendue, et le rouvre', function () {
    $url = "/admin/{$this->shop->slug}/customers";
    $this->actingAs($this->admin)->get($url)->assertOk();

    $this->shop->update(['is_active' => false]);
    $this->actingAs($this->admin->fresh())->get($url)->assertRedirect('/admin/login');
    $this->assertGuest();
    $this->actingAs($this->admin->fresh())->getJson('/api/pos/session/check')->assertStatus(401);

    // À la connexion : la vraie raison, à qui connaît le mot de passe
    auth()->logout();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $login = fn () => Livewire::test(Login::class)->fillForm(['email' => 'gerant@example.test', 'password' => 'motdepasse-test'])->call('authenticate');
    $login()->assertSee('suspendu');
    $this->assertGuest();

    // Le super admin y entre toujours
    $this->actingAs($this->boss)->get($url)->assertOk();
    auth()->logout();

    $this->shop->update(['is_active' => true]);
    $login()->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($this->admin->fresh());
});

it('laisse travailler dans l’autre entreprise quand une seule est suspendue', function () {
    ($this->join)($this->admin, $this->other);
    $this->shop->update(['is_active' => false]);
    $user = $this->admin->fresh();

    expect($user->canAccessCompany($this->shop->id))->toBeFalse()->and($user->canAccessCompany($this->other->id))->toBeTrue()
        ->and($user->getTenants(Filament::getPanel('admin'))->pluck('id')->all())->toBe([$this->other->id]);
    $this->actingAs($user)->get("/admin/{$this->shop->slug}/customers")->assertNotFound();
    $this->actingAs($user)->get("/admin/{$this->other->slug}/customers")->assertOk();
});

// ── Modules ─────────────────────────────────────

it('règle les modules pour toutes les entreprises, et vider le cache n’efface rien', function () {
    ($this->system)();
    Livewire::test(FeaturesManagement::class)->set('globalFeatures.hr', false)->call('saveGlobalFeatures');
    expect($this->shop->isModuleEnabled('hr'))->toBeFalse();

    Artisan::call('cache:clear');
    expect($this->shop->isModuleEnabled('hr'))->toBeFalse()->and($this->shop->isModuleEnabled('pos'))->toBeTrue();
    Livewire::test(FeaturesManagement::class)->assertSet('globalFeatures.hr', false)->assertSet('globalFeatures.pos', true);
});

it('règle les modules d’une seule entreprise dans son onglet', function () {
    ($this->system)();
    $this->shop->update(['settings' => ['autre' => 'gardé']]);

    Livewire::test(FeaturesManagement::class)
        ->assertDontSee('Enregistrer pour cette entreprise')
        ->set('tab', 'company')->assertSee('Choisir une entreprise')
        ->set('selectedCompanyId', (string) $this->shop->id)->assertSee('Enregistrer pour cette entreprise')
        ->set('companyFeatures.tontine', false)->call('saveCompanyFeatures')
        ->set('selectedCompanyId', '')->assertDontSee('Enregistrer pour cette entreprise');

    expect($this->shop->fresh()->isModuleEnabled('tontine'))->toBeFalse()->and($this->shop->fresh()->settings['autre'])->toBe('gardé')
        ->and($this->other->fresh()->isModuleEnabled('tontine'))->toBeTrue();

    // Depuis la fiche de l'entreprise, le lien ouvre directement son onglet
    Livewire::withQueryParams(['entreprise' => $this->shop->id])->test(FeaturesManagement::class)
        ->assertSet('tab', 'company')->assertSet('companyFeatures.tontine', false);
});

it('ferme avec chaque module exactement les écrans annoncés', function () {
    $panel = Filament::getPanel('admin');
    $screens = [...$panel->getResources(), ...$panel->getPages()];
    $this->actingAs($this->admin);
    Filament::setCurrentPanel($panel);
    $open = function () use ($screens): array {
        Filament::setTenant($this->shop->fresh(), true);

        return array_values(array_filter($screens, fn (string $screen) => $screen::canAccess()));
    };
    $all = $open();

    foreach (Modules::all() as $key => $module) {
        $this->shop->update(['settings' => ['modules' => [$key => false]]]);
        expect(array_values(array_diff($all, $open())))->toEqualCanonicalizing($module['screens'], "module {$key}");
    }
});

it('ferme aussi l’adresse et les rapports d’un module coupé', function () {
    $this->shop->update(['settings' => ['modules' => ['tontine' => false, 'quotes' => false, 'expenses' => false]]]);
    $this->actingAs($this->admin);

    foreach (['savers', 'quotes', 'expenses'] as $page) {
        $this->get("/admin/{$this->shop->slug}/{$page}")->assertForbidden();
    }
    $this->get("/admin/{$this->shop->slug}/customers")->assertOk();
    expect(Reports::allows('tontine', $this->admin, $this->shop))->toBeFalse()->and(Reports::allows('depenses', $this->admin, $this->shop))->toBeFalse()
        ->and(Reports::allows('finance', $this->admin, $this->shop))->toBeTrue();
});

it('ne fait disparaître aucun écran à la mise à jour, et reprend le réglage général', function () {
    $migration = require database_path('migrations/2026_12_30_000001_create_system_settings_table.php');
    $migration->down();
    // Avant : les cases « clients » et « devis » étaient décochées sans aucun effet, « RH » en avait un
    Cache::put('global_features_settings', ['accounting' => false, 'customers' => false]);
    $this->shop->update(['settings' => ['modules' => ['hr' => false, 'quotes' => false, 'banking' => false], 'autre' => 1]]);
    $this->other->update(['settings' => ['modules' => ['customers' => false]]]);

    // Code en place mais migration pas encore lancée : l'application répond quand même
    expect($this->shop->isModuleEnabled('accounting'))->toBeFalse();

    $migration->up();
    Artisan::call('cache:clear');

    expect($this->shop->fresh()->settings)->toBe(['modules' => ['hr' => false], 'autre' => 1])
        ->and($this->other->fresh()->settings)->toBeNull()
        ->and($this->shop->fresh()->isModuleEnabled('accounting'))->toBeFalse()
        ->and($this->shop->fresh()->isModuleEnabled('customers'))->toBeTrue();
});

// ── Utilisateurs et accès ───────────────────────

it('refuse un e-mail déjà pris et montre l’entreprise de chacun', function () {
    ($this->system)();
    Livewire::test(CreateUser::class)
        ->fillForm(['name' => 'Double', 'email' => 'gerant@example.test', 'password' => 'motdepasse-test'])
        ->call('create')->assertHasFormErrors(['email' => 'unique']);

    Livewire::test(ListUsers::class)->assertSee('Boutique Un')
        ->filterTable('company', $this->shop->id)->assertCanSeeTableRecords([$this->admin])->assertCanNotSeeTableRecords([$this->boss]);

    // Se retirer soi-même le droit fermerait l'espace pour de bon
    Livewire::test(EditUser::class, ['record' => $this->boss->id])->assertFormFieldIsDisabled('is_super_admin');
    Livewire::test(EditUser::class, ['record' => $this->admin->id])->assertFormFieldIsEnabled('is_super_admin')
        ->fillForm(['name' => 'Gérant'])->call('save')->assertHasNoFormErrors();
});

it('ouvre toutes les pages de l’espace au super admin, et à lui seul', function () {
    $pages = ['/system', '/system/companies', '/system/companies/create', "/system/companies/{$this->shop->id}/edit", '/system/users', '/system/features-management', '/system/tutorial-videos', '/system/backups'];
    foreach ($pages as $page) {
        $this->actingAs($this->boss)->get($page)->assertOk();
        $this->actingAs($this->admin)->get($page)->assertForbidden();
    }
    $this->actingAs($this->boss)->get('/system/companies')->assertSee('Entreprises')->assertDontSee('GestStock')->assertDontSee('Companies');
});
