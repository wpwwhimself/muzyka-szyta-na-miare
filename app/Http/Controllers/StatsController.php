<?php

namespace App\Http\Controllers;

use andcarpi\Popper\Facades\Popper;
use App\Mail\InvoiceReady;
use App\Mail\MassPayment;
use App\Mail\PaymentReturned;
use App\Models\CalendarFreeDay;
use App\Models\CostType;
use App\Models\GigPriceDefault;
use App\Models\GigPricePlace;
use App\Models\GigPriceRate;
use App\Models\IncomeType;
use App\Models\Invoice;
use App\Models\InvoiceQuest;
use App\Models\MoneyTransaction;
use App\Models\Quest;
use App\Models\Request as ModelsRequest;
use App\Models\Song;
use App\Models\SongWorkTime;
use App\Models\Status;
use App\Models\StatusChange;
use App\Models\Top10;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StatsController extends Controller
{
    public function dashboard(){
        //helpers
        $quest_pricings = array_combine(
            DB::table("prices")->orderBy("indicator")->pluck("service")->toArray(),
            array_map(
                fn($el) => Song::where("price_code", "regexp", $el)->count(),
                DB::table("prices")->orderBy("indicator")->pluck("indicator")->toArray()
            )
        );
        arsort($quest_pricings);
        $recent_income = MoneyTransaction::visible()
            ->where("typable_type", IncomeType::class)
            ->whereDate("date", ">=", Carbon::today()->subYear()->firstOfMonth())
            ->selectRaw("DATE_FORMAT(date, '%y-%m') as month,
                sum(amount) as sum,
                round(avg(amount), 2) as mean")
            ->groupBy("month")
            ->orderBy("month")
            ->get();
        $recent_costs_extended = MoneyTransaction::visible()
            ->where("typable_type", CostType::class)
            ->whereDate("date", ">=", Carbon::today()->subYear()->firstOfMonth())
            ->where("typable_id", "<>", 3)
            ->selectRaw("DATE_FORMAT(date, '%y-%m') as month,
                sum(amount) as sum,
                round(avg(amount), 2) as mean,
                sum(if(typable_id = 1, amount, 0)) as sum_ads,
                sum(if(typable_id = 1, amount, 0)) / sum(amount) as perc_ads,
                sum(if(typable_id = 2, amount, 0)) as sum_eq,
                sum(if(typable_id = 2, amount, 0)) / sum(amount) as perc_eq,
                sum(if(typable_id = 4, amount, 0)) as sum_bank,
                sum(if(typable_id = 4, amount, 0)) / sum(amount) as perc_bank,
                sum(if(typable_id = 5, amount, 0)) as sum_os,
                sum(if(typable_id = 5, amount, 0)) / sum(amount) as perc_os
                ")
            ->groupBy("month")
            ->orderBy("month")
            ->get();
        $recent_income = $recent_income->pluck("sum", "month")->mergeRecursive($recent_income->pluck("mean", "month"));
        $recent_costs = $recent_costs_extended->pluck("sum", "month")->mergeRecursive(($recent_costs_extended)->pluck("mean", "month"));
        foreach($recent_income->mergeRecursive($recent_costs)->filter(fn($el) => count($el) < 4) as $month => $value){
            $recent_income = $recent_income->union([$month => [0, 0]]);
            $recent_costs = $recent_costs->union([$month => [0, 0]]);
        }
        $recent_income = $recent_income->sortKeys();
        $recent_costs = $recent_costs->sortKeys();
        $recent_gross = $recent_income->mergeRecursive($recent_costs)
            ->map(fn($i, $label) => ["label" => $label, "value" => $i[0] - $i[2]]);
        $finances_total = [
            "przychody" => MoneyTransaction::visible()
                ->where("typable_type", IncomeType::class)
                ->whereDate("date", ">=", Carbon::today()->subYears(2))
                ->get()
                ->groupBy(fn ($mt) => $mt->date->format("Y-m"))
                ->map(fn ($mt) => $mt->sum("amount"))
                ->sortKeys(),
            "koszty" => MoneyTransaction::where("typable_type", CostType::class)
                ->whereDate("date", ">=", Carbon::today()->subYears(2))
                ->where("typable_id", "<>", 3)
                ->get()
                ->groupBy(fn ($mt) => $mt->date->format("Y-m"))
                ->map(fn ($mt) => $mt->sum("amount"))
                ->sortKeys(),
        ];
        $recent_costs_extended = $recent_costs_extended->mapWithKeys(fn ($el) => [$el->month => $el->toArray()]);

        $finances_total = collect($finances_total)->map(fn ($data) => $this->fillInMissingMonthlyData($data));
        $finances_total_quarterly = $finances_total->map(fn ($data) => $data
            ->sliding(3, 3)
            ->mapWithKeys(fn ($d) => [implode(" – ", [$d->keys()[0], $d->keys()[2]]) => $d->sum()])
        );
        $finances_total_sum = $finances_total->map(fn ($data) => ["razem" => $data->sliding(12, 12)->map(fn ($d) => $d->sum())]);
        $recent_income_alltime = MoneyTransaction::visible()
            ->where("typable_type", IncomeType::class)
            ->whereDate("date", ">=", "2020-01-01")
            ->selectRaw("DATE_FORMAT(date, '%y-') as year,
                sum(amount) as sum,
                round(avg(amount), 2) as mean")
            ->groupBy("year")
            ->orderBy("year")
            ->get();
        $recent_costs_alltime = MoneyTransaction::where("typable_type", CostType::class)->selectRaw("DATE_FORMAT(created_at, '%y-') as year,
                sum(amount) as sum,
                round(avg(amount), 2) as mean")
            ->whereDate("date", ">=", "2020-01-01")
            ->where("typable_id", "<>", 3)
            ->groupBy("year")
            ->orderBy("year")
            ->get();
        $recent_income_alltime = $recent_income_alltime->pluck("sum", "year")->mergeRecursive($recent_income_alltime->pluck("mean", "year"));
        $recent_costs_alltime = $recent_costs_alltime->pluck("sum", "year")->mergeRecursive(($recent_costs_alltime)->pluck("mean", "year"));
        foreach($recent_income_alltime->mergeRecursive($recent_costs_alltime)->filter(fn($el) => count($el) < 4) as $year => $value){
            $recent_income_alltime = $recent_income_alltime->union([$year => [0, 0]]);
            $recent_costs_alltime = $recent_costs_alltime->union([$year => [0, 0]]);
        }
        $recent_income_alltime = $recent_income_alltime->sortKeys();
        $recent_costs_alltime = $recent_costs_alltime->sortKeys();
        $recent_gross_alltime = collect($recent_income_alltime)
            ->mergeRecursive($recent_costs_alltime)
            ->map(fn($val, $key) => ["label" => $key, "value" => round($val[0] - $val[2], 2)]);
        $client_exp_raw = User::clients()->withCount("questsDone")
            ->get()
            ->mapWithKeys(fn ($u) => [$u->display_name => $u->quests_done_count])
            ->mergeRecursive(User::clients()->get()->mapWithKeys(fn ($u) => [$u->display_name => $u->extra_exp]))
            ->mapWithKeys(fn($val, $key) => [$key => $val[0] + $val[1]])
            ->countBy()
            ->toArray();
        function client_exp_tally($raw, $low = 0, $high = INF){
            $ret = 0;
            foreach($raw as $key => $val){
                if($key >= $low && $key <= $high){
                    $ret += $val;
                }
            }
            return $ret;
        }

        // soft deadlines
        $soft_deadline_count = [];
        foreach(DB::table(DB::raw("(SELECT distinct `date`, deadline, datediff(deadline, `date`) as difference
                FROM status_changes
                LEFT JOIN quests ON re_quest_id = quests.id
                WHERE new_status_id = 15 AND deadline is not NULL
                GROUP BY re_quest_id
                ORDER BY re_quest_id, `date`) as x "))
            ->selectRaw("difference, count(*) as count")
            ->groupBy("difference")
            ->orderBy("difference")
            ->pluck("count", "difference") as $deadline => $count){
                $label = ($deadline <= -1) ? "<= -1" : (
                    ($deadline >= 7) ? ">= 7" : $deadline
                );
                $soft_deadline_count[$label] = ["label" => $label, "value" => ($soft_deadline_count[$label]["value"] ?? 0) + $count];
            }

        // hard deadlines
        // $hard_deadline_count = [];
        // foreach(DB::table(DB::raw("(SELECT distinct `date`, hard_deadline, datediff(hard_deadline, `date`) as difference
        //         FROM status_changes
        //         LEFT JOIN quests on re_quest_id = quests.id
        //         WHERE new_status_id = 19
        //             AND hard_deadline IS NOT NULL
        //         ORDER BY re_quest_id, status_changes.id DESC) as x"))
        //     ->selectRaw("difference, count(*) as count")
        //     ->groupBy("difference")
        //     ->orderBy("difference")
        //     ->pluck("count", "difference") as $deadline => $count){
        //         $label = ($deadline <= -7) ? "<= -7" : (
        //             ($deadline >= 7) ? ">= 7" : $deadline
        //         );
        //         $hard_deadline_count[$label] = ["label" => $label, "value" => ($hard_deadline_count[$label]["value"] ?? 0) + $count];
        //     }

        // income per hour
        $income_per_h = DB::table(DB::raw(<<<SQL
            (
                select
                    swt.song_id,
                    sec_to_time(sum(time_to_sec(swt.time_spent))) as time_spent_sum,
                    sum(time_to_sec(swt.time_spent)) / 3600 as time_spent_sum_hours
                from song_work_times swt
                where swt.now_working = false
                group by swt.song_id
            ) swtsummary
                join (
                    select
                        s.id,
                        substring(q.created_at, 3, 5) as `month`,
                        count(q.id) as quest_count,
                        sum(q.price) as quest_price_sum
                    from songs s
                        left join quests q on s.id = q.song_id
                    group by s.id, substring(q.created_at, 3, 5)
                    order by quest_count desc
                ) songs_and_quests on songs_and_quests.id = swtsummary.song_id
        SQL))
            ->selectRaw(<<<SQL
                `month`,
                sum(time_spent_sum_hours) as `time_spent_sum_hours`,
                sum(quest_price_sum) as `quest_price_sum`,
                round(sum(quest_price_sum) / sum(time_spent_sum_hours), 2) as `income_per_hour`
            SQL)
            ->groupBy("month")
            ->orderByDesc("month")
            ->limit(12)
            ->get()
            ->map(fn($val) => ["label" => $val->month, "value" => $val->income_per_hour])
            ->sortBy("label");

        $stats = [
            "summary" => [
                "general" => [
                    "biznes kręci się od" => BEGINNING()->diff(Carbon::now())->format("%yl %mm %dd"),
                    "skończone questy" => Quest::where("status_id", 19)->count(),
                    "poznani klienci" => User::count(),
                    "przychody w sumie" => as_pln(MoneyTransaction::visible()->where("typable_type", IncomeType::class)->sum("amount"), 2, ",", " "),
                ],
                "quest_types" => [
                    "split" => DB::table("quests")
                        ->selectRaw("type, count(*) as count")
                        ->join("quest_types", DB::raw("left(quests.song_id, 1)"), "quest_types.code")
                        ->groupBy("type")
                        ->orderByDesc("count")
                        ->pluck("count", "type"),
                    "total" => Quest::count(),
                ],
                "quest_pricings" => [
                    "split" => array_slice($quest_pricings, 0, 6),
                    "total" => Song::where("price_code", "not regexp", "^\d*\.\d*$")->count(),
                ],
                "income_total" => $recent_gross_alltime,
            ],
            "quests" => [
                "recent" => [
                    "main" => [
                        "nowe" => Quest::where("created_at", ">=", Carbon::today()->subMonths(1))->count(),
                        "ukończone" => Quest::where("updated_at", ">=", Carbon::today()->subMonths(1))->where("status_id", 19)->count(),
                        "debiutanckie" => User::where("created_at", ">=", Carbon::today()->subMonths(1))->count(),
                        "max poprawek" => StatusChange::where("date", ">=", Carbon::today()->subMonths(1))->whereIn("new_status_id", [16, 26])->groupBy("re_quest_id")->selectRaw("count(*) as count")->orderByDesc("count")->limit(1)->value("count"),
                    ],
                    "compared_to" => [
                        "nowe" => Quest::whereBetween("created_at", [Carbon::today()->subMonths(2), Carbon::today()->subMonths(1)])->count(),
                        "ukończone" => Quest::whereBetween("updated_at", [Carbon::today()->subMonths(2), Carbon::today()->subMonths(1)])->where("status_id", 19)->count(),
                        "debiutanckie" => User::whereBetween("created_at", [Carbon::today()->subMonths(2), Carbon::today()->subMonths(1)])->count(),
                        "max poprawek" => StatusChange::whereBetween("date", [Carbon::today()->subMonths(2), Carbon::today()->subMonths(1)])->whereIn("new_status_id", [16, 26])->groupBy("re_quest_id")->selectRaw("count(*) as count")->orderByDesc("count")->limit(1)->value("count"),
                    ],
                ],
                "statuses" => [
                    "split" => Quest::join("statuses", "statuses.id", "status_id")
                        ->groupBy("status_name", "status_id")
                        ->orderBy("status_id")
                        ->selectRaw("status_id, status_name, count(*) as count")
                        ->pluck("count", "status_name"),
                    "total" => Quest::count(),
                ],
                "corrections" => [
                    "rows" => StatusChange::whereIn("new_status_id", [16, 26])
                        ->groupBy("re_quest_id")
                        ->orderByDesc("Liczba poprawek")
                        ->limit(10)
                        ->join("quests", "re_quest_id", "quests.id", "left")
                        ->join("users", "quests.client_id", "users.id", "left")
                        ->join("songs", "quests.song_id", "songs.id", "left")
                        ->join("genres", "songs.genre_id", "genres.id", "left")
                        ->selectRaw("re_quest_id as 'ID zlecenia',
                            users.display_name as 'Klient',
                            songs.title as 'Tytuł utworu',
                            genres.name as 'Gatunek utworu',
                            count(*) as 'Liczba poprawek'")
                        ->get()
                        ->toArray(),
                    "footer" => DB::table(DB::raw("(SELECT re_quest_id, count(*) as count
                            FROM status_changes
                            WHERE new_status_id in (16, 26) AND date > '2023-01-01'
                            GROUP BY re_quest_id) as x"))
                        ->selectRaw("'średnio poprawek' as label, avg(count) as aver")
                        ->pluck("aver", "label"),
                ],
                "deadlines" => [
                    "soft" => $soft_deadline_count,
                    // "hard" => $hard_deadline_count,
                ],
                "requests" => [
                    "split" => ModelsRequest::join("statuses", "statuses.id", "status_id")
                        ->groupBy("status_name", "status_id")
                        ->orderByDesc("status_id")
                        ->selectRaw("status_id, status_name, count(*) as count")
                        ->pluck("count", "status_name"),
                    "total" => ModelsRequest::count(),
                ],
            ],
            "clients" => [
                "summary" => [
                    "split" => [
                        "zaufani" => User::where("trust", 1)->count(),
                        "krętacze" => User::where("trust", -1)->count(),
                        "patroni" => User::where("helped_showcasing", 2)->count(),
                        "bez zleceń" => User::withCount("questsDone")
                            ->having("quests_done_count", 0)
                            ->where("extra_exp", 0)
                            ->count(),
                        "kobiety" => User::clients()
                            ->get()
                            ->filter(fn($client) => $client->is_woman)
                            ->count(),
                    ],
                    "total" => User::clients()->get()->count(),
                ],
                "exp" => [
                    ["label" => "1", "value" => client_exp_tally($client_exp_raw, 1, 1)],
                    ["label" => "2-3", "value" => client_exp_tally($client_exp_raw, 2, 3)],
                    ["label" => "4-".(VETERAN_FROM()-1), "value" => client_exp_tally($client_exp_raw, 4, VETERAN_FROM()-1)],
                    ["label" => "".VETERAN_FROM()."+", "value" => client_exp_tally($client_exp_raw, VETERAN_FROM())],
                ],
                "new" => User::whereDate("created_at", ">=", Carbon::today()->subYear()->firstOfMonth())
                    ->whereDate("created_at", ">=", BEGINNING())
                    ->selectRaw("DATE_FORMAT(created_at, '%y-%m') as month,
                        count(*) as count")
                    ->groupBy("month")
                    ->orderBy("month")
                    ->get()
                    ->map(fn ($i) => ["label" => $i->month, "value" => $i->count]),
                "pickiness" => [
                    "high" => [
                        "rows" => User::clients()
                            ->get()
                            ->sortByDesc("pickiness")
                            ->take(10)
                            ->map(fn($item, $key) => [
                                "Nazwisko" => $item->name_and_badges,
                                "Wybredność" => $item->pickiness * 100 . "%",
                            ])
                            ->values(),
                    ],
                    // "low" => [
                    //     "rows" => User::withCount("questsDone")
                    //         ->where("trust", ">", -1)
                    //         ->having("quests_done_count", ">", 0)
                    //         ->join("quests", "client_id", "users.id")
                    //         ->orderByDesc("quests.updated_at")
                    //         ->distinct("client_name")
                    //         ->get()
                    //         ->sortBy("pickiness")
                    //         ->take(5)
                    //         ->map(fn($item, $key) => [
                    //             "Nazwisko" => $item->client_name,
                    //             "Wybredność" => $item->pickiness * 100 . "%",
                    //         ])
                    //         ->values(0),
                    // ],
                ],
                "most_active" => [
                    "rows" => Top10::whereHasMorph(
                            "entity",
                            [User::class],
                            fn($q) => $q->where("type", "active")
                        )
                        ->get()
                        ->map(fn($item, $key) => [
                            "Nazwisko" => $item->entity->name_and_badges,
                            "Liczba zleceń" => $item->entity->questsRecent()->count(),
                        ])
                        ->sortByDesc("Liczba zleceń")
                        ->values(),
                ],
            ],
            "finances" => [
                "income" => $recent_income->map(fn($vals, $month) => ["label" => $month, "value" => $vals[0]]),
                "prop" => $recent_income->map(fn($vals, $month) => ["label" => $month, "value" => $vals[1]]),
                "prop_per_h" => $income_per_h,
                "costs" => $recent_costs->map(fn($vals, $month) => [
                    "label" => $month,
                    "value" => $vals[0],
                    "value_label" => implode("<br>", [
                        "📣: " . as_pln($recent_costs_extended[$month]["sum_ads"] ?? 0) . " (" . round(($recent_costs_extended[$month]["perc_ads"] ?? 0) * 100) . "%)",
                        "📦: " . as_pln($recent_costs_extended[$month]["sum_eq"] ?? 0) . " (" . round(($recent_costs_extended[$month]["perc_eq"] ?? 0) * 100) . "%)",
                        "💰: " . as_pln($recent_costs_extended[$month]["sum_bank"] ?? 0) . " (" . round(($recent_costs_extended[$month]["perc_bank"] ?? 0) * 100) . "%)",
                        "🚚: " . as_pln($recent_costs_extended[$month]["sum_os"] ?? 0) . " (" . round(($recent_costs_extended[$month]["perc_os"] ?? 0) * 100) . "%)",
                    ])
                ]),
                "gross" => $recent_gross,
                "total" => [
                    "income" => [
                        "main" => $finances_total_quarterly["przychody"]->take(-4)
                            ->merge(["razem" => $finances_total_sum["przychody"]["razem"]->last()]),
                        "compared_to" => $finances_total_quarterly["przychody"]->take(4)
                            ->merge(["razem" => $finances_total_sum["przychody"]["razem"]->first()]),
                    ],
                ],
            ],
            "songs" => [
                "time_summary" => [
                    "średnio na całość" => DB::table(DB::raw("(".SongWorkTime::groupBy("song_id")
                            ->selectRaw("sec_to_time(sum(time_to_sec(time_spent))) as sum, song_id")
                            ->toSql().") as x"))
                        ->selectRaw("date_format(sec_to_time(avg(time_to_sec(sum))), '%k:%i') as mean")
                        ->value("mean"),
                    "średnio elementów" => DB::table(DB::raw("(".SongWorkTime::groupBy("song_id")
                            ->selectRaw("count(song_id) as count")
                            ->toSql().") as x"))
                        ->where("count", ">", 1)
                        ->average("count"),
                ],
                // "time_genres" => [
                //     "main" => DB::table(DB::raw("(".SongWorkTime::join("songs", "song_id", "songs.id", "left")
                //             ->groupBy(["song_id", "genre_id"])
                //             ->selectRaw("song_id, genre_id, sec_to_time(sum(time_to_sec(time_spent))) as time_spent")
                //             ->toSql().") as x"))
                //         ->groupBy("genre_id")
                //         ->join("genres", "genre_id", "genres.id")
                //         ->selectRaw("name, date_format(sec_to_time(avg(time_to_sec(time_spent))), '%k:%i') as mean")
                //         ->orderByDesc("mean")
                //         ->pluck("mean", "name"),
                //     "main_raw" => DB::table(DB::raw("(".SongWorkTime::join("songs", "song_id", "songs.id", "left")
                //             ->groupBy(["song_id", "genre_id"])
                //             ->selectRaw("song_id, genre_id, sum(time_to_sec(time_spent)) as time_spent")
                //             ->toSql().") as x"))
                //         ->groupBy("genre_id")
                //         ->join("genres", "genre_id", "genres.id")
                //         ->selectRaw("name, avg(time_spent) as mean")
                //         ->orderByDesc("mean")
                //         ->pluck("mean", "name"),
                //     "compared_to_raw" => DB::table(DB::raw("(".SongWorkTime::join("songs", "song_id", "songs.id", "left")
                //             ->groupBy(["song_id", "genre_id"])
                //             // ->whereDate("since", "<", Carbon::today()->subMonth()) //TODO naprawić
                //             ->selectRaw("song_id, genre_id, sum(time_to_sec(time_spent)) as time_spent")
                //             ->toSql().") as x"))
                //         ->groupBy("genre_id")
                //         ->join("genres", "genre_id", "genres.id")
                //         ->selectRaw("name, avg(time_spent) as mean")
                //         ->orderByDesc("mean")
                //         ->pluck("mean", "name"),
                // ],
            ],
        ];

        return view("pages.".user_role().".stats", array_merge(
            ["title" => "GUS"],
            compact("stats"),
        ));
    }
    public function statsImport(Request $rq){
        $rq->file("json")->storeAs("/", "stats.json");
        return back()->with("toast", ["success", "Dane zaktualizowane"]);
    }

    public function gigsDashboard()
    {
        $range_in_months = 12;

        $gig_transactions = MoneyTransaction::fromGigs()
            ->where("date", ">=", today()->subMonths($range_in_months)->firstOfMonth())
            ->get();
        $one_month_back = $gig_transactions->filter(fn ($gt) => $gt->date->gte(today()->subMonths(1)));
        $two_months_back = $gig_transactions->filter(fn ($gt) => $gt->date->gte(today()->subMonths(2)) && $gt->date->lt(today()->subMonths(1)));
        $monthly = $gig_transactions->groupBy(fn ($gt) => $gt->date->format("y-m"))
            ->map(fn ($ts) => [
                "sum" => $ts->sum("amount"),
                "split" => $ts->groupBy("typable_id")->map(fn ($ts) => $ts->sum("amount")),
            ])
            ->sortKeys();
        $max_monthly = $monthly->max("sum");

        $stats = [
            "summary" => [
                "general" => [
                    "łącznie grań" => $gig_transactions->count(),
                    "zarobki w sumie" => as_pln($gig_transactions->sum("amount")),
                    "średnio /mc" => as_pln($gig_transactions->sum("amount") / $range_in_months),
                ],
            "gig_types" => [
                    "split" => $gig_transactions->countBy(fn ($gt) => $gt->typable->name),
                    "total" => $gig_transactions->count(),
                ],
            ],
            "gigs" => [
                "recent" => [
                    "main" => [
                        "samodzielnie" => $one_month_back->filter(fn ($gt) => Str::contains($gt->typable->name, "sam"))->count(),
                        "gościnnie" => $one_month_back->filter(fn ($gt) => Str::contains($gt->typable->name, "z kimś"))->count(),
                        "organy" => $one_month_back->filter(fn ($gt) => Str::contains($gt->typable->name, "organy"))->count(),
                        "koncert" => $one_month_back->filter(fn ($gt) => Str::contains($gt->typable->name, "koncert"))->count(),
                    ],
                    "compared_to" => [
                        "samodzielnie" => $two_months_back->filter(fn ($gt) => Str::contains($gt->typable->name, "sam"))->count(),
                        "gościnnie" => $two_months_back->filter(fn ($gt) => Str::contains($gt->typable->name, "z kimś"))->count(),
                        "organy" => $two_months_back->filter(fn ($gt) => Str::contains($gt->typable->name, "organy"))->count(),
                        "koncert" => $two_months_back->filter(fn ($gt) => Str::contains($gt->typable->name, "koncert"))->count(),
                    ],
                    "main_list" => $one_month_back->sortByDesc("date"),
                ],
            ],
            "finances" => array_merge(
                [
                    "income" => $monthly
                        ->map(fn ($data, $month) => [
                            "value" => $data["sum"],
                            "label" => $month,
                        ])
                ],
                collect([3, 4, 5, 6])
                    ->mapWithKeys(fn ($type_id) => [
                        "income_$type_id" => $monthly
                            ->map(fn ($data, $month) => [
                                "value" => $data["split"][$type_id] ?? 0,
                                "label" => $month,
                            ])
                    ])
                    ->toArray()
            ),
        ];

        return view("pages.".user_role().".stats.gigs", compact(
            "stats",
            "range_in_months",
            "max_monthly"
        ));
    }

    public function financeDashboard(){
        $this_month = [
            "zarobiono" => MoneyTransaction::visible()
                ->where("typable_type", IncomeType::class)
                ->whereDate("date", ">=", Carbon::today()->firstOfMonth())
                ->whereDate("date", "<=", Carbon::today()->lastOfMonth())
                ->sum("amount"),
            "wydano" => MoneyTransaction::where("typable_type", CostType::class)
                ->whereDate("date", ">=", Carbon::today()->firstOfMonth())
                ->whereDate("date", "<=", Carbon::today()->lastOfMonth())
                ->where("typable_id", "!=", 3)
                ->sum("amount"),
            "wypłacono" => MoneyTransaction::where("typable_type", CostType::class)
                ->whereDate("date", ">=", Carbon::today()->firstOfMonth())
                ->whereDate("date", "<=", Carbon::today()->lastOfMonth())
                ->where("typable_id", 3)
                ->sum("amount"),
        ];

        $saturation = collect($this->runMonthlyPaymentLimit(0)["saturation"])
            ->map(fn ($sat, $month) => [
                "label" => "+$month",
                "value" => $sat,
            ]);

        $unpaids = User::has("questsUnpaid")
            ->where("is_forgotten", false)
            ->get()
            ->sortBy("display_name");

        $recent = MoneyTransaction::visible()->where("typable_type", IncomeType::class)->orderByDesc("created_at")->limit(10)->get();
        foreach($recent as $i){
            $i->quest = Quest::find($i->re_quest_id);
            $i->new_status = Status::find($i->new_status_id);
        }

        $returns = Quest::where("status_id", 18)
            ->where("paid", true)
            ->get()
        ;

        return view("pages.".user_role().".finance", array_merge(
            ["title" => "Centrum Finansowe"],
            compact(
                "unpaids", "recent", "this_month", "saturation", "returns"
            ),
        ));
    }
    public function financePay(Request $rq){
        if(Auth::id() === 0) return back()->with("toast", ["error", OBSERVER_ERROR()]);
        $quest_ids = array_keys($rq->except("_token"));
        if(empty($quest_ids)) return back()->with("toast", ["error", "Zaznacz zlecenia"]);

        $clients_quests = [];
        foreach($quest_ids as $id){
            $quest = Quest::find($id);
            $amount_to_pay = $quest->price - $quest->payments_sum;

            // opłać zlecenia
            BackController::newStatusLog(
                $id,
                32,
                $amount_to_pay,
                $quest->client_id,
                $quest->user->can_be_mailed,
            );
            MoneyTransaction::create([
                "typable_type" => IncomeType::class,
                "typable_id" => 1,
                "relatable_type" => Quest::class,
                "relatable_id" => $id,
                "date" => today(),
                "amount" => $amount_to_pay,
            ]);

            // opłacanie faktury
            $invoice = InvoiceQuest::where("quest_id", $id)
            ->get()
            ->filter(fn($val) => !($val->isPaid))
            ->first();
            $invoice?->update(["paid" => $invoice->paid + $amount_to_pay]);
            // opłacanie faktury macierzystej
            $invoice = $invoice?->mainInvoice;
            $invoice?->update(["paid" => $invoice->paid + $amount_to_pay]);

            $quest->update(["paid" => (MoneyTransaction::where([
                "typable_type" => IncomeType::class,
                "typable_id" => 1,
                "relatable_type" => Quest::class,
                "relatable_id" => $quest->id,
            ])->sum("amount") >= $quest->price)]);

            // zbierz zlecenia dla konkretnych adresatów
            $clients_quests[$quest->client_id][] = $quest;
        }

        // roześlij maile, jeśli można
        $clients_informed = [];
        foreach($clients_quests as $client_id => $quests){
            $client = User::find($client_id);
            if($client->can_be_mailed){
                Mail::to($client->email)->send(new MassPayment($quests));
                $clients_informed[$client_id] = 1;
            }else{
                $clients_informed[$client_id] = 0;
            }
        }
        $clients_informed_count = array_count_values($clients_informed);
        $clients_informed_output = (isset($clients_informed_count[1]) && $clients_informed_count[1] == count($clients_informed)) ? "wszyscy dostali maile"
            : ($clients_informed_count[0] == count($clients_informed) ? "nikt nie dostał maila" : ($clients_informed_count[1]."/".count($clients_informed)." klientów dostało maila"));

        return back()->with("toast", ["success", "Zlecenia opłacone, $clients_informed_output"]);
    }

    public function financePayout(float $amount) {
        if(Auth::id() === 0) return back()->with("toast", ["error", OBSERVER_ERROR()]);
        MoneyTransaction::where("typable_type", CostType::class)->create([
            "typable_type" => CostType::class,
            "typable_id" => CostType::where("name", "like", "%wypłaty%")->first()->id,
            "description" => "sam sobie",
            "amount" => $amount,
            "date" => today(),
        ]);
        return back()->with("toast", ["success", "Wykonano wypłatę kwoty ." . _c_(as_pln($amount))]);
    }

    public function financeReturn(string $quest_id, bool $budget = false) {
        $quest = Quest::find($quest_id);
        $payments_sum = $quest->payments_sum;

        if (!$budget) {
            // wypłata
            BackController::newStatusLog(
                $quest_id,
                34,
                -$payments_sum,
                $quest->client_id
            );
            MoneyTransaction::create([
                "typable_type" => CostType::class,
                "typable_id" => 6,
                "relatable_type" => Quest::class,
                "relatable_id" => $quest_id,
                "date" => today(),
                "amount" => $payments_sum,
            ]);
        } else {
            // przesunięcie na budżet
            StatusChange::where("re_quest_id", $quest_id)
                ->where("new_status_id", 32)
                ->where("changed_by", $quest->client_id)
                ->update(["re_quest_id" => null]);
            MoneyTransaction::where([
                "typable_type" => IncomeType::class,
                "typable_id" => 1,
                "relatable_type" => Quest::class,
                "relatable_id" => $quest_id,
            ])->update([
                "relatable_type" => User::class,
                "relatable_id" => $quest->client_id,
                "typable_id" => 2,
            ]);

            $quest->user->update([
                "budget" => $quest->user->budget += $payments_sum,
            ]);
        }

        // oznacz jako nieopłacony
        $quest->update(["paid" => false]);

        $flash_content = "Zwrot wpisany" . (($budget) ? ", budżet zmieniony" : "");

        if($quest->user->can_be_mailed && !$budget){
            Mail::to($quest->user->email)->send(new PaymentReturned($quest->fresh()));
            StatusChange::where(["re_quest_id" => $quest_id, "new_status_id" => 34])->first()->update(["mail_sent" => true]);
            $flash_content .= ", mail wysłany";
        }
        if($quest->user->contact_preference != "email"){
            // StatusChange::where(["re_quest_id" => $rq->quest_id, "new_status_id" => $rq->status_id])->first()->update(["mail_sent" => false]);
            $flash_content .= ", ale wyślij wiadomość";
        }

        return back()->with("toast", ["success", $flash_content]);
    }
    public function financeSummary(Request $rq){
        $gains = MoneyTransaction::visible()
            ->where("typable_type", IncomeType::class)
            ->whereDate("date", "like", (Carbon::today()->subMonths($rq->subMonths ?? 0)->format("Y-m"))."%")
            ->where("amount", ">", 0)
            ->orderByDesc("date");
        $losses = MoneyTransaction::visible()
            ->where("typable_type", CostType::class)
            ->whereDate("date", "like", (Carbon::today()->subMonths($rq->subMonths ?? 0)->format("Y-m"))."%")
            ->orderByDesc("date");

        $losses_payments = (clone $losses)->whereIn("typable_id", [3, 6])->sum("amount");
        $losses_other = (clone $losses)->sum("amount") - $losses_payments;

        $balance_now = MoneyTransaction::visible()->where(["typable_type" => IncomeType::class])->sum("amount")
            - MoneyTransaction::visible()->where("typable_type", CostType::class)->whereDate("date", ">=", BEGINNING())->sum("amount");

        $summary = [
            "Zarobiono" => $gains->sum("amount"),
            "Wydano" => $losses_other,
            "Wypłacono" => $losses_payments,
            "Saldo na dziś" => $balance_now,
            "Można wypłacić" => round(max($balance_now - setting("msznm_min_account_balance"), 0), 2),
        ];
        $gains = $gains->get();
        $losses = $losses->get();

        return view("pages.".user_role().".finance-summary", array_merge(
            ["title" => "Raport przepływów"],
            compact("gains", "losses", "summary")
        ));
    }

    public function invoices(Request $rq){
        $invoices = Invoice::orderByDesc("updated_at")->get();
        $client = ($rq->fillfor) ? User::findOrFail($rq->fillfor) : null;
        $quest_id = $rq->quest;

        return view("pages.".user_role().".invoices", array_merge(
            ["title" => "Lista faktur"],
            compact("invoices", "client", "quest_id")
        ));
    }

    public function invoice($id, Request $rq){
        $invoice = Invoice::with("quests")->findOrFail($id);
        if (!(is_archmage() || $invoice->quests->map(fn ($q) => $q->client_id)->contains(Auth::id()))) return abort(403, "Nie masz uprawnień do tej faktury.");

        return (substr($rq->path(), 0, 3) == "api")
            ? response()->json(["invoice" => $invoice])
            : view("pages.".user_role().".invoice", array_merge(
                ["title" => "Faktura nr ".$invoice->fullCode],
                compact("invoice"),
            ));
    }
    public function invoiceVisibility(Request $rq){
        if(Auth::id() === 0) return back()->with("toast", ["error", OBSERVER_ERROR()]);
        $invoice = Invoice::find($rq->id);
        $invoice->update(["visible" => $rq->visible]);

        $res = $rq->visible ? "Faktura widoczna" : "Faktura schowana";
        $sent = null;

        if ($rq->visible) {
            $users = $invoice->quests->map(fn ($q) => $q->user)->unique();
            foreach ($users as $u) {
                if (!$u->can_be_mailed) continue;

                $sent = Mail::to($u->email)->send(new InvoiceReady($invoice, $u));
                if (!empty($sent)) $res .= ", wiadomość wysłana do: ". $u->display_name;
            }
        }

        return back()->with("toast", ["success", $res]);
    }
    public function invoiceAdd(Request $rq){
        if(Auth::id() === 0) return back()->with("toast", ["error", OBSERVER_ERROR()]);
        $invoice_quests = [];
        $totals = ["amount" => 0, "paid" => 0];
        foreach(Quest::whereIn("id", explode(" ", $rq->quests))->get() as $quest){
            $invoice_quests[$quest->id] = [
                "amount" => $quest->price - $quest->allInvoices?->filter(fn($invoice) => $invoice->id != $rq->id)->sum("paid"),
                "paid" => ($quest->paid ? $quest->price - $quest->allInvoices?->filter(fn($invoice) => $invoice->id != $rq->id)->sum("paid") : 0),
                "primary" => count($quest->allInvoices?->filter(fn($invoice) => $invoice->id != $rq->id)) == 0,
            ];
            foreach(["amount", "paid"] as $i){
                $totals[$i] += $invoice_quests[$quest->id][$i];
            }
        }

        $invoice = Invoice::updateOrCreate([
            "id" => $rq->id,
        ], [
            "is_check" => $rq->has("is_check"),
            "visible" => false,
            "amount" => $totals["amount"],
            "paid" => $totals["paid"],

            "payer_name" => $rq->payer_name,
            "payer_title" => $rq->payer_title,
            "payer_address" => $rq->payer_address,
            "payer_nip" => $rq->payer_nip,
            "payer_regon" => $rq->payer_regon,
            "payer_email" => $rq->payer_email,
            "payer_phone" => $rq->payer_phone,

            "receiver_name" => $rq->receiver_name,
            "receiver_title" => $rq->receiver_title,
            "receiver_address" => $rq->receiver_address,
            "receiver_nip" => $rq->receiver_nip,
            "receiver_regon" => $rq->receiver_regon,
            "receiver_email" => $rq->receiver_email,
            "receiver_phone" => $rq->receiver_phone,

            "ksef_number" => $rq->ksef_number,
        ]);
        InvoiceQuest::where("invoice_id", $rq->id)->delete();

        foreach($invoice_quests as $quest_id => $values){
            InvoiceQuest::create([
                "invoice_id" => $invoice->id,
                "quest_id" => $quest_id,
                "primary" => $values["primary"],
                "amount" => $values["amount"],
                "paid" => $values["paid"],
            ]);
        }

        return redirect()->route("invoice", ["id" => $invoice->id])->with("toast", ["success", ($rq->id) ? "Dokument poprawiony" : "Dokument utworzony"]);
    }

    public function costs()
    {
        return redirect()->route("admin.model.list", ["model" => "money-transactions"]);
    }

    public function modCost(Request $rq){
        if(Auth::id() === 0) return back()->with("toast", ["error", OBSERVER_ERROR()]);
        $fields = [
            "typable_id" => $rq->cost_type_id,
            "typable_type" => CostType::class,
            "description" => $rq->desc,
            "amount" => $rq->amount,
            "date" => $rq->created_at,
            "relatable_type" => $rq->relatable_type,
            "relatable_id" => $rq->relatable_id,
        ];
        if($rq->id) MoneyTransaction::find($rq->id)->update($fields);
        else MoneyTransaction::create($fields);

        return back()->with("toast", ["success", "Gotowe"]);
    }

    public function costTypes(){
        $types = CostType::all();

        return view("pages.".user_role().".cost-types", array_merge(
            ["title" => "Typy kosztów"],
            compact("types"),
        ));
    }
    public function modCostType(Request $rq){
        if(Auth::id() === 0) return back()->with("toast", ["error", OBSERVER_ERROR()]);
        $fields = ["name" => $rq->name, "desc" => $rq->desc];
        if($rq->id) CostType::find($rq->id)->update($fields);
        else CostType::create($fields);

        return back()->with("toast", ["success", "Gotowe"]);
    }

    #region file size report
    public function fileSizeReport()
    {
        $safes = self::getFileSizeData()["sizes"];
        $summary_size = 0;
        $summary_size_for_delete = 0;
        foreach ($safes as $safe) {
            $summary_size += $safe["size"];
            $summary_size_for_delete += ($safe["size"] * $safe["is_too_old"]);
            $sizes[] = [
                "label" => implode("<br>", [
                    implode("", [
                        "<a href='".route("admin.model.edit", ["model" => "songs", "id" => $safe["song_id"]])."' target='_blank'>",
                        "<strong>",
                        $safe["song_id"],
                        "</strong>",
                        "</a>",
                    ]),
                    implode("", [
                        "<span class='".($safe["is_too_old"] ? "accent error" : null)."' ".Popper::pop(new Carbon($safe["modtime"])).">",
                        (new Carbon($safe["modtime"]))->diffForHumans(),
                        "</span>",
                    ]),
                ]),
                "value" => round($safe["size"] / pow(2, 20)),
            ];
        }
        usort($sizes, fn ($a, $b) => $b["value"] <=> $a["value"]);
        foreach (["summary_size", "summary_size_for_delete"] as $summary_var) {
            $$summary_var = number_format($$summary_var / pow(2, 20), 0, ",", " ") . " MB";
        }

        return view("pages.".user_role().".file-size-report", array_merge(
            ["title" => "Raport zajętości serwera"],
            compact(
                "sizes", "summary_size", "summary_size_for_delete",
            ),
        ));
    }

    public static function getFileSizeData()
    {
        $safes = Storage::disk()->directories("safe");
        $sizes = [];

        foreach($safes as $safe){
            $song_id = preg_replace('/.*\/(.{4}).*/', '$1', $safe);
            $files = Storage::files($safe);
            $size = 0;
            $modtime = 0;
            foreach($files as $file){
                $size += Storage::size($file);
                if(Storage::lastModified($file) > $modtime) $modtime = Storage::lastModified($file);
            }
            $is_too_old = now()->subDays(setting("msznm_safe_old_enough"))->gte(new Carbon($modtime));

            $sizes[] = compact(
                "safe",
                "song_id",
                "size",
                "modtime",
                "is_too_old",
            );
        }

        return compact("sizes");
    }
    #endregion

    public function questsCalendar(){
        $free_days = CalendarFreeDay::orderBy("date")->whereDate("date", ">=", Carbon::today())->get();

        return view("pages.".user_role().".quests-calendar", array_merge(
            ["title" => "Grafik zleceń"],
            compact(
                "free_days"
            ),
        ));
    }
    public function qcModFreeDay(Request $rq){
        if($rq->mode == "add"){
            CalendarFreeDay::create(["date" => $rq->date]);
        }else{
            CalendarFreeDay::where("date", $rq->date)->delete();
        }
        return back()->with("toast", ["success", "Dzień wolny ".($rq->mode == "add" ? "dodany" : "usunięty")]);
    }

    #region price calc
    public static function runPriceCalc($labels, $client_id, $quoting = false)
    {
        if($client_id == null) $client_id = $_POST['client_id'] ?? null; //odczyt tak, bo nie chce złapać argumentu
        $client = User::find($client_id);
        $price_schema = pricing($client_id);

        $price = 0; $multiplier = 1; $positions = [];

        $price_list = DB::table("prices")
            ->select(["indicator", "service", "quest_type_id", "operation", "price_$price_schema AS price"])
            ->get();

        if($quoting){
            if($client?->is_veteran && !strpos($labels, "=")) $labels .= "=";
            if($client?->is_patron && !strpos($labels, "-")) $labels .= "-";
            if($client?->is_favourite && !strpos($labels, "!")) $labels .= "!";
        }

        $quest_type_present = null;
        foreach($price_list as $cat){
            preg_match_all("/$cat->indicator/", $labels, $matches);
            if(count($matches[0]) > 0):
                // nuty do innego typu zlecenia za pół ceny
                $quest_type_present ??= $cat->quest_type_id;
                $price_to_add = $cat->price;
                if($cat->quest_type_id == 2 && $quest_type_present != 2) $price_to_add /= 2;

                switch($cat->operation){
                    case "+":
                        $price += $price_to_add * count($matches[0]);
                        array_push($positions, [$cat->service, _c_(as_pln($price_to_add * count($matches[0])))]);
                        break;
                    case "*":
                        $multiplier += $price_to_add * count($matches[0]);
                        $sign = ($price_to_add >= 0) ? "+" : "-";
                        array_push($positions, [$cat->service, $sign._c_(count($matches[0]) * abs($price_to_add) * 100)."%"]);
                        break;
                }
            endif;
        }

        $price *= $multiplier;
        $override = false;

        // minimal price
        $minimal_price = ($quest_type_present && !preg_match("/#/", $labels))
            ? QUEST_MINIMAL_PRICES()[$quest_type_present]
            : 0;
        $minimal_price_output = 0;
        if($price < $minimal_price){
            $price = $minimal_price;
            $minimal_price_output = $minimal_price;
            $override = true;
        }

        // manual price override
        if(preg_match_all("/\d+[\.\,]?\d+/", $labels, $matches)){
            $price = floatval(str_replace(",",".",$matches[0][0]));
            $override = true;
        }

        return [
            "price" => _c_(round($price)),
            "positions" => $positions,
            "override" => $override,
            "labels" => $labels,
            "minimal_price" => $minimal_price_output,
        ];
    }

    public static function runMonthlyPaymentLimit($price)
    {
        //scheduled and received payments
        $saturation = [
            //this month
            MoneyTransaction::visible()->whereDate("date", ">=", Carbon::today()->firstOfMonth())->where("typable_type", IncomeType::class)->sum("amount")
            + Quest::where("paid", 0)
                ->whereNotIn("status_id", [17, 18])
                ->whereHas("user", fn($q) => $q->whereBetween("trust", [0, 3]))
                ->where(fn($q) => $q
                    ->whereDate("delayed_payment", "<", Carbon::today()->addMonthNoOverflow()->firstOfMonth())
                    ->orWhereNull("delayed_payment"))
                ->sum("price")
            + ModelsRequest::whereIn("status_id", [5])
                ->where(fn($q) => $q
                    ->whereDate("delayed_payment", "<", Carbon::today()->addMonthNoOverflow()->firstOfMonth())
                    ->orWhereNull("delayed_payment"))
                ->sum("price"),

            //next month (scheduled)
            Quest::where("paid", 0)
                ->whereNotIn("status_id", [17, 18])
                ->whereHas("user", fn($q) => $q->whereBetween("trust", [0, 3]))
                ->where(fn($q) => $q
                    ->whereDate("delayed_payment", ">=", Carbon::today()->addMonthNoOverflow()->firstOfMonth())
                    ->whereDate("delayed_payment", "<=", Carbon::today()->addMonthNoOverflow()->lastOfMonth()))
                ->sum("price")
            + ModelsRequest::whereIn("status_id", [5])
                ->where(fn($q) => $q
                    ->whereDate("delayed_payment", ">=", Carbon::today()->addMonthNoOverflow()->firstOfMonth())
                    ->whereDate("delayed_payment", "<=", Carbon::today()->addMonthNoOverflow()->lastOfMonth()))
                ->sum("price"),

            //neeeeeeext month (scheduled)
            Quest::where("paid", 0)
                ->whereNotIn("status_id", [17, 18])
                ->whereHas("user", fn($q) => $q->whereBetween("trust", [0, 3]))
                ->where(fn($q) => $q
                    ->whereDate("delayed_payment", ">=", Carbon::today()->addMonthsNoOverflow(2)->firstOfMonth())
                    ->whereDate("delayed_payment", "<=", Carbon::today()->addMonthsNoOverflow(2)->lastOfMonth()))
                ->sum("price")
            + ModelsRequest::whereIn("status_id", [5])
                ->where(fn($q) => $q
                    ->whereDate("delayed_payment", ">=", Carbon::today()->addMonthsNoOverflow(2)->firstOfMonth())
                    ->whereDate("delayed_payment", "<=", Carbon::today()->addMonthsNoOverflow(2)->lastOfMonth()))
                ->sum("price"),
        ];

        $when_to_ask = 0;
        $limit_corrected = INCOME_LIMIT() * 0.82;
        while($when_to_ask < 2){
            if($saturation[$when_to_ask] + ($price ?? 0) < $limit_corrected) break;
            else $when_to_ask++;
        }

        return compact(
            "saturation",
            "when_to_ask",
            "limit_corrected",
        );
    }

    public function priceCalc(Request $request){
        $data = $this->runPriceCalc($request->labels, $request->client_id, $request->quoting);

        return response()->json([
            "data" => $data,
            "table" => view("components.re_quests.price-summary", [
                "price" => $data["price"],
                "positions" => $data["positions"],
                "override" => $data["override"],
                "labels" => $data["labels"],
                "minimalPrice" => $data["minimal_price"],
            ])->render(),
        ]);
    }

    public function monthlyPaymentLimit(Request $rq){
        $data = $this->runMonthlyPaymentLimit($rq->amount);

        return response()->json([
            "data" => $data,
            "table" => view("components.re_quests.monthly-payment-limit", [
                "saturation" => $data["saturation"],
                "whenToAsk" => $data["when_to_ask"],
                "limitCorrected" => $data["limit_corrected"],
            ])->render(),
        ]);
    }

    public function taxes(Request $rq) {
        $fiscal_year = $rq->fiscalYear ?? date("Y") - 1;

        $money = [
            "Przychody" => MoneyTransaction::visible()
                ->where("typable_type", IncomeType::class)
                ->whereBetween("date", ["$fiscal_year-01-01", "$fiscal_year-12-31"])
                ->sum("amount"),
            "Koszty" => MoneyTransaction::where("typable_type", CostType::class)->whereBetween("created_at", ["$fiscal_year-01-01", "$fiscal_year-12-31"])
                ->whereNotIn("typable_id", [3])
                ->sum("amount"),
        ];
        $money["Dochody"] = $money["Przychody"] - $money["Koszty"];
        $money["Podatek"] = tax_calc($money["Dochody"]);

        return view("pages.".user_role().".taxes", array_merge(
            ["title" => "Kwestie podatkowe"],
            compact(
                "fiscal_year",
                "money",
            ),
        ));
    }
    #endregion price calc

    #region gig-price
    public function gigPriceSuggest()
    {
        $defaults = [
            "Dojazd" => GigPriceDefault::relatedTo("drive")->get(),
            "Granie" => GigPriceDefault::relatedTo("show")->get(),
        ];
        $rates = GigPriceRate::orderBy("value")->get()
            ->map(fn ($r) => ["value" => $r->value, "label" => $r->label . " (" . _c_(as_pln($r->value)) . "/h)"]);
        $places = GigPricePlace::orderBy("name")->get()
            ->map(fn ($p) => ["value" => (strtolower($p->name) . "|" . $p->distance_km), "label" => $p->name . " (" . $p->distance_km . " km)"]);

        return view("pages.".user_role().".gig-price.suggest", array_merge(
            ["title" => "Wycena grania"],
            compact("defaults", "rates", "places"),
        ));
    }
    #endregion

    public function addGigTransaction(Request $rq)
    {
        $data = $rq->except("_token");
        $data["typable_type"] = IncomeType::class;
        $data["is_hidden"] = true;

        MoneyTransaction::create($data);

        return redirect()->route("stats-gigs")->with("toast", ["success", "Dodano transakcję"]);
    }

    private function fillInMissingMonthlyData(Collection $data)
    {
        $data_earliest = $data->keys()->min();
        $data_latest = $data->keys()->max();
        for ($year = Str::before($data_earliest, "-"); $year <= Str::before($data_latest, "-"); $year++) {
            for ($month = 1; $month <= 12; $month++) {
                $monthpretty = Str::padLeft($month, 2, "0");
                if ("$year-$monthpretty" < $data_earliest || "$year-$monthpretty" > $data_latest) {
                    continue;
                }
                if (!isset($data[$year . "-" . $monthpretty])) {
                    $data[$year . "-" . $monthpretty] = 0;
                }
            }
        }

        return $data->sortKeys();
    }
}
