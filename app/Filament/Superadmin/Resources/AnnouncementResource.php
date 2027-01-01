<?php

namespace App\Filament\Superadmin\Resources;

use App\Filament\Superadmin\Resources\AnnouncementResource\Pages;
use App\Models\Announcement;
use App\Support\DateHelper;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class AnnouncementResource extends Resource
{
    protected static ?string $model = Announcement::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';
    protected static ?string $navigationGroup = 'Contenu';
    protected static ?int $navigationSort = 40;
    protected static ?string $navigationLabel = 'Annonces';
    protected static ?string $modelLabel = 'annonce';
    protected static ?string $pluralModelLabel = 'annonces';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Aperçu')
                ->description('Ce que vos utilisateurs verront en haut de leur tableau de bord.')
                ->schema([
                    Forms\Components\Placeholder::make('preview')
                        ->hiddenLabel()
                        ->content(fn (Forms\Get $get) => new HtmlString(view('filament.partials.announcement-preview', [
                            'style' => $get('style'),
                            'title' => $get('title') ?: 'Votre titre',
                            'message' => $get('message'),
                            'button' => $get('button_label'),
                        ])->render())),
                ]),

            Forms\Components\Section::make('Message')
                ->description('Écrivez {nom} ou {boutique} : chacun verra son nom et celui de sa boutique.')
                ->schema([
                    Forms\Components\TextInput::make('title')
                        ->label('Titre')
                        ->required()
                        ->maxLength(120)
                        ->live(debounce: 500)
                        ->placeholder('Ex : Bonne fête de Tabaski, {nom} !'),
                    Forms\Components\Textarea::make('message')
                        ->label('Message')
                        ->rows(3)
                        ->maxLength(600)
                        ->live(debounce: 500),
                    Forms\Components\Select::make('style')
                        ->label('Style')
                        ->options(Announcement::STYLES)
                        ->default('fete')
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live(),
                    Forms\Components\TextInput::make('button_label')
                        ->label('Texte du bouton')
                        ->maxLength(30)
                        ->live(debounce: 500)
                        ->placeholder('J’ai compris')
                        ->helperText('Ce bouton ferme l’annonce pour de bon, pour la personne qui clique.'),
                ]),

            Forms\Components\Section::make('Pour qui, et quand')
                ->schema([
                    Forms\Components\Select::make('company_id')
                        ->label('Entreprise')
                        ->relationship('company', 'name')
                        ->searchable()
                        ->preload()
                        ->placeholder('Toutes les entreprises')
                        ->columnSpanFull(),
                    Forms\Components\DatePicker::make('starts_on')
                        ->label('Premier jour')
                        ->required()
                        ->default(fn () => DateHelper::now()->toDateString()),
                    Forms\Components\DatePicker::make('ends_on')
                        ->label('Dernier jour')
                        ->afterOrEqual('starts_on')
                        ->validationMessages(['after_or_equal' => 'Le dernier jour ne peut pas être avant le premier.'])
                        ->helperText('Ce jour est compté. Vide : l’annonce reste jusqu’à ce que vous l’arrêtiez.'),
                    Forms\Components\Toggle::make('is_active')
                        ->label('Annonce active')
                        ->default(true)
                        ->helperText('Éteignez pour la retirer tout de suite, sans la supprimer.'),
                ])->columns(2),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->label('Titre')
                    ->searchable()
                    ->weight('bold')
                    ->wrap(),
                Tables\Columns\TextColumn::make('status')
                    ->label('État')
                    ->badge()
                    ->getStateUsing(fn (Announcement $record) => $record->status())
                    ->color(fn (string $state) => match ($state) {
                        'En ligne' => 'success',
                        'Programmée' => 'info',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('company.name')
                    ->label('Pour')
                    ->placeholder('Toutes les entreprises'),
                Tables\Columns\TextColumn::make('starts_on')
                    ->label('Du')
                    ->date('d/m/Y')
                    ->sortable(),
                Tables\Columns\TextColumn::make('ends_on')
                    ->label('Au')
                    ->date('d/m/Y')
                    ->placeholder('Sans fin')
                    ->sortable(),
                Tables\Columns\TextColumn::make('readers_count')
                    ->label('Vue par')
                    ->counts('readers')
                    ->formatStateUsing(fn (int $state) => $state . ($state > 1 ? ' personnes' : ' personne')),
                Tables\Columns\ToggleColumn::make('is_active')
                    ->label('Active'),
            ])
            ->defaultSort('starts_on', 'desc')
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->emptyStateHeading('Aucune annonce')
            ->emptyStateDescription('Écrivez un message : il s’affichera en haut du tableau de bord de vos utilisateurs.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAnnouncements::route('/'),
            'create' => Pages\CreateAnnouncement::route('/create'),
            'edit' => Pages\EditAnnouncement::route('/{record}/edit'),
        ];
    }
}
