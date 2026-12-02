<?php

namespace App\Support;

use App\Models\Allotment;
use App\Models\Bid;
use App\Models\Offer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Securities reaching maturity within the next 30 days (today included), soonest first,
 * for the investor and sponsor (TSP) dashboards, with investor / investor-class filters
 * and the rows for the Excel/CSV export.
 *
 * "Investor class" is the bid's investor type (PFA, Bank, ...), as on the allotment screen.
 */
class UpcomingMaturities
{
    public const WINDOW_DAYS = 30;

    /** Allotments that have become actual holdings. */
    private const SETTLED = [Allotment::APPROVED, Allotment::LODGED];

    /** Filters from the query string: ?maturity_investor=...&maturity_class=... */
    public static function filters(Request $request): array
    {
        return [
            'investor' => self::text($request->query('maturity_investor')),
            'class' => self::text($request->query('maturity_class')),
        ];
    }

    /**
     * The investor's own holdings: one row per offer, with the amount allotted to them.
     * Only the class filter applies (the investor is always themselves).
     *
     * @return array{rows: Collection, options: array}
     */
    public static function forInvestor(User $user, array $filters = []): array
    {
        $bids = Bid::where('user_id', $user->id)
            ->whereHas('offer', function (Builder $q) {
                self::maturing($q)->whereHas('allotment', function (Builder $a) {
                    $a->whereIn('status', self::SETTLED);
                });
            })
            ->whereHas('allotmentItem', function (Builder $q) {
                $q->where('allotted', '>', 0);
            })
            ->with('offer', 'allotmentItem')
            ->get();

        $rows = self::matching($bids, ['class' => $filters['class'] ?? null])
            ->groupBy('offer_id')->map(function (Collection $group) {
                return self::row($group->first()->offer, self::allotted($group));
            })->sortBy('maturity_date')->values();

        return ['rows' => $rows, 'options' => ['investors' => [], 'classes' => self::classOptions($bids)]];
    }

    /**
     * Launched offers the institution sponsors or co-sponsors. Unfiltered, the amount is the
     * total allotted once the allotment is settled. With an investor or class filter, only
     * offers those investors are in remain, and the amount is what was allotted to them.
     *
     * @return array{rows: Collection, options: array}
     */
    public static function forInstitution(int $institutionId, array $filters = []): array
    {
        $offers = self::maturing(Offer::visibleToInstitution($institutionId))
            ->with(['allotment:id,offer_id,status,total_allotted', 'bids' => function ($q) {
                $q->where('status', Bid::ACTIVE)->with('allotmentItem');
            }])
            ->orderBy('maturity_date')
            ->get();

        $filtered = ($filters['investor'] ?? null) !== null || ($filters['class'] ?? null) !== null;
        $everyone = collect();
        $rows = collect();

        foreach ($offers as $offer) {
            $settled = $offer->allotment && in_array($offer->allotment->status, self::SETTLED, true);
            // Once settled, only investors who were allotted something hold the security.
            $holders = $settled
                ? $offer->bids->filter(function (Bid $bid) {
                    return $bid->allotmentItem && (float) $bid->allotmentItem->allotted > 0;
                })
                : $offer->bids;
            $everyone = $everyone->concat($holders);

            if (! $filtered) {
                $rows->push(self::row($offer, $settled ? (float) $offer->allotment->total_allotted : null));

                continue;
            }
            $match = self::matching($holders, $filters);
            if ($match->isNotEmpty()) {
                $rows->push(self::row($offer, $settled ? self::allotted($match) : null));
            }
        }

        return ['rows' => $rows, 'options' => [
            'investors' => $everyone->pluck('investor_name')->filter()->unique()->sort()->values()->all(),
            'classes' => self::classOptions($everyone),
        ]];
    }

    public static function headings(string $amountHeading): array
    {
        return ['Offer ID', 'Issuer', 'Security type', 'Maturity date', 'Days to maturity', $amountHeading];
    }

    public static function exportRows(Collection $rows): array
    {
        return $rows->map(function (array $row) {
            return [$row['reference'], $row['issuer_name'], $row['security_type_label'], $row['maturity_date'], $row['days_to_maturity'], $row['amount'] ?? ''];
        })->all();
    }

    public static function title(array $filters): string
    {
        $parts = [];
        if (($filters['investor'] ?? null) !== null) {
            $parts[] = 'Investor: '.$filters['investor'];
        }
        if (($filters['class'] ?? null) !== null) {
            $parts[] = 'Investor class: '.self::classLabel($filters['class']);
        }

        return 'Upcoming Maturities (next '.self::WINDOW_DAYS.' days)'.($parts ? ' — '.implode(', ', $parts) : '');
    }

    private static function matching(Collection $bids, array $filters): Collection
    {
        $investor = $filters['investor'] ?? null;
        $class = $filters['class'] ?? null;

        return $bids->filter(function (Bid $bid) use ($investor, $class) {
            return ($investor === null || $bid->investor_name === $investor)
                && ($class === null || $bid->investor_type === $class);
        });
    }

    private static function allotted(Collection $bids): float
    {
        return (float) $bids->sum(function (Bid $bid) {
            return $bid->allotmentItem ? (float) $bid->allotmentItem->allotted : 0;
        });
    }

    private static function classOptions(Collection $bids): array
    {
        return $bids->pluck('investor_type')->filter()->unique()->map(function (string $type) {
            return ['value' => $type, 'label' => self::classLabel($type)];
        })->sortBy('label')->values()->all();
    }

    private static function classLabel(string $type): string
    {
        return (string) config('eoffering.investor_types.'.$type, $type);
    }

    private static function text($value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    private static function maturing(Builder $query): Builder
    {
        $today = Carbon::today();

        return $query->where('status', Offer::LIVE)
            ->whereDate('maturity_date', '>=', $today)
            ->whereDate('maturity_date', '<=', $today->copy()->addDays(self::WINDOW_DAYS));
    }

    private static function row(Offer $offer, ?float $amount): array
    {
        return [
            'id' => $offer->id,
            'reference' => $offer->reference,
            'issuer_name' => $offer->issuer_name,
            'security_type_label' => $offer->security_type_label,
            'maturity_date' => $offer->maturity_date->toDateString(),
            'days_to_maturity' => Carbon::today()->diffInDays($offer->maturity_date->copy()->startOfDay()),
            'amount' => $amount,
        ];
    }
}
