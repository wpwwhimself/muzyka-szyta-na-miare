<?php

namespace App\Models;

use Wpwwhimself\Shipyard\Traits\HasStandardAttributes;
use Wpwwhimself\Shipyard\Traits\HasStandardFields;
use Wpwwhimself\Shipyard\Traits\HasStandardScopes;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\Support\Str;
use Mattiverse\Userstamps\Traits\Userstamps;

class Composition extends Model
{
    //

    public const META = [
        "label" => "Kompozycje",
        "icon" => "music",
        "description" => "Byty nadrzędne dla utworów. Każda kompozycja może mieć wiele wykonań, przechowywanych jako utwory.",
        "role" => "archmage",
        "ordering" => 1,
        "defaultSort" => "title",
    ];

    protected $fillable = [
        "title",
        "composer",
        "songmap",
        "lyrics",
        "melody",
        "dj_set_id",
    ];

    #region presentation
    public function __toString(): string
    {
        return $this->full_title;
    }

    public function optionLabel(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->full_title,
        );
    }

    public function displayTitle(): Attribute
    {
        return Attribute::make(
            get: fn () => view("shipyard::components.app.h", [
                "lvl" => 3,
                "icon" => $this->icon ?? self::META["icon"],
                "attributes" => new ComponentAttributeBag([
                    "role" => "card-title",
                ]),
                "slot" => $this->title ?? "Bez tytułu",
            ])->render(),
        );
    }

    public function rawTitle(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->full_title,
        );
    }

    public function displaySubtitle(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->composer,
        );
    }

    public function displayMiddlePart(): Attribute
    {
        return Attribute::make(
            get: fn () => view("shipyard::components.app.model.badges", [
                "badges" => $this->badges,
            ])->render()
            . view("shipyard::components.ui.button", [
                "icon" => "bullhorn",
                "pop" => "Podglad w katalogu",
                "action" => route("catalog", ["composition" => $this->id]),
                "attributes" => new ComponentAttributeBag([
                    "target" => "_blank",
                ]),
                "slot" => null,
            ])->render()
            . view("shipyard::components.app.model.connections-preview", [
                "connections" => self::getConnections(),
                "model" => $this,
            ])->render(),
        );
    }
    #endregion

    #region fields
    use HasStandardFields;

    public const FIELDS = [
        "title" => [
            "type" => "text",
            "label" => "Tytuł",
            "icon" => "badge-account",
        ],
        "composer" => [
            "type" => "text",
            "label" => "Kompozytor",
            "icon" => "account-music",
        ],
        "songmap" => [
            "type" => "text",
            "label" => "Budowa utworu",
            "icon" => "view-list",
        ],
        "lyrics" => [
            "type" => "TEXT",
            "label" => "Tekst",
            "icon" => "playlist-music",
        ],
        "melody" => [
            "type" => "ABC",
            "label" => "Linia melodyczna",
            "icon" => "music-clef-treble",
        ],
    ];

    public const CONNECTIONS = [
        "songs" => [
            "model" => Song::class,
            "mode" => "many-reverse",
            // "field_name" => "",
            // "field_label" => "Przypisane:",
        ],
        "tags" => [
            "model" => SongTag::class,
            "mode" => "many",
        ],
        "djSet" => [
            "model" => DjSet::class,
            "mode" => "one",
        ],
    ];

    public const ACTIONS = [
        [
            "icon" => "bullhorn",
            "label" => "Podgląd w katalogu",
            "show-on" => "edit",
            "route" => "catalog",
            "params" => ["composition" => "id"],
            "role" => "technical",
        ],
    ];
    #endregion

    // use CanBeSorted;
    public const SORTS = [
        "title" => [
            "label" => "Tytuł",
            "compare-using" => "field",
            "discr" => "title",
        ],
        "composer" => [
            "label" => "Kompozytor",
            "compare-using" => "field",
            "discr" => "composer",
        ],
    ];

    public const FILTERS = [
        "title" => [
            "label" => "Tytuł",
            // "icon" => "badge-account",
            "compare-using" => "field",
            "discr" => "title",
            "type" => "text",
            "operator" => "regexp",
        ],
        "composer" => [
            "label" => "Kompozytor",
            // "icon" => "badge-account",
            "compare-using" => "field",
            "discr" => "composer",
            "type" => "text",
            "operator" => "regexp",
        ],
        "djready" => [
            "label" => "Gotowy na koncert",
            "icon" => "headphones",
            "compare-using" => "function",
            "discr" => "is_dj_ready",
            "type" => "select",
            "operator" => "=",
            "selectData" => [
                "options" => [
                    ["label" => "Tak", "value" => 1],
                    ["label" => "Nie", "value" => 0],
                ],
                "emptyOption" => "Wszystkie",
            ],
        ],
        "tagged" => [
            "label" => "Otagowane",
            "icon" => "tag-multiple",
            "compare-using" => "function",
            "discr" => "is_tagged",
            "type" => "select",
            "operator" => "=",
            "selectData" => [
                "options" => [
                    ["label" => "Tak", "value" => 1],
                    ["label" => "Nie", "value" => 0],
                ],
                "emptyOption" => "Wszystkie",
            ],
        ],
    ];

    public const EXTRA_SECTIONS = [
        "preview" => [
            "title" => "Podgląd treści",
            "icon" => "headphones",
            "show-on" => "edit",
            "component" => "dj.composition-preview",
            // "role" => "",
        ],
    ];

    #region scopes
    use HasStandardScopes;

    public function scopeForConnection($query)
    {
        return $this->orderBy("title")
            ->orderBy("composer");
    }

    public static function getDjReady()
    {
        return self::all()
            ->filter(fn ($c) => $c->is_dj_ready)
            ->sortBy("title");
    }
    #endregion

    #region attributes
    protected function casts(): array
    {
        return [
            //
        ];
    }

    protected $appends = [
        "full_title",
        "dj_preview",
    ];

    use HasStandardAttributes;

    public function badges(): Attribute
    {
        return Attribute::make(
            get: fn () => [
                [
                    "label" => "Gotowy na koncert",
                    "icon" => model_icon("dj-sets"),
                    "class" => "accent success",
                    // "style" => "",
                    "condition" => $this->is_dj_ready,
                ],
                // [
                //     "html" => "",
                // ],
            ],
        );
    }

    public function tagsPreview(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->tags
                ->map(fn ($t) => $t->icon)
                ->join("") ?: null,
        );
    }

    public function djPreview(): Attribute
    {
        return Attribute::make(
            get: fn () => view("components.dj.composition-preview", [
                "data" => $this,
            ])->render(),
        );
    }

    public function fullTitle(): Attribute
    {
        return Attribute::make(
            get: fn () => implode(' – ', array_filter([
                $this->composer,
                $this->title ?? 'utwór bez tytułu',
            ], fn($v) => !empty($v))),
        );
    }

    public function isDjReady(): Attribute
    {
        return Attribute::make(
            get: fn () => !empty($this->songmap) && !empty($this->lyrics),
        );
    }

    public function isTagged(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->tags()->count() > 0,
        );
    }

    public function lyricsPretty(): Attribute
    {
        $lyrics_pretty = [];
        $current_part = null;
        foreach (preg_split("/[\r\n]{1,2}/", $this->lyrics) as $line) {
            if (Str::startsWith($line, "//")) {
                $current_part = Str::after($line, "//");
                continue;
            }
            $lyrics_pretty[$current_part] ??= "";
            if ($lyrics_pretty[$current_part] !== "") $lyrics_pretty[$current_part] .= "<br>";
            $lyrics_pretty[$current_part] .= $line;
        }

        return Attribute::make(
            get: fn () => $lyrics_pretty,
        );
    }

    public function melodyPretty(): Attribute
    {
        $melody_pretty = [];
        $current_part = null;
        foreach (preg_split("/[\r\n]{1,2}/", $this->melody) as $line) {
            if (Str::startsWith($line, "//")) {
                $current_part = Str::after($line, "//");
                continue;
            }
            $melody_pretty[$current_part] ??= "";
            if ($melody_pretty[$current_part] !== "") $melody_pretty[$current_part] .= "\n";
            $melody_pretty[$current_part] .= $line;
        }

        return Attribute::make(
            get: fn () => $melody_pretty,
        );
    }
    #endregion

    #region relations
    public function songs()
    {
        return $this->hasMany(Song::class);
    }

    public function tags()
    {
        return $this->belongsToMany(SongTag::class);
    }

    public function djSet()
    {
        return $this->belongsTo(DjSet::class);
    }
    #endregion

    #region helpers
    #endregion
}
