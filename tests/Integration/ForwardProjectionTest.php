<?php

namespace Tests\Integration;

use App\Models\AccessToken;
use App\Models\Account;
use App\Tag;
use App\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ForwardProjectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Freeze time so seeded dates and the controller's now()-based windows align.
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 12, 0, 0));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Create a user + tag with a steady $10/day history over the 7d window. */
    private function seedHistory(): array
    {
        $user = factory(User::class)->create();
        $tag = factory(Tag::class)->create(['user_id' => $user->id]);
        $token = factory(AccessToken::class)->create();
        $account = factory(Account::class)->create(['access_token_id' => $token->id]);

        for ($i = 7; $i >= 1; $i--) {
            $tag->transactions()->create([
                'name' => 'history-' . $i,
                'is_possible_subscription' => false,
                'is_subscription' => false,
                'amount' => 10,
                'account_id' => $account->account_id,
                'date' => Carbon::now()->subDays($i),
                'pending' => 0,
                'transaction_id' => Str::random(32),
                'transaction_type' => 'debit',
            ]);
        }

        return [$user, $tag];
    }

    /** Hit the projection endpoint and return the forward series under "current". */
    private function project(User $user, Tag $tag, array $purchases = [])
    {
        $params = ['scope' => $tag->id, 'duration' => '7d'];
        if (!empty($purchases)) {
            $params['purchases'] = $purchases;
        }
        $response = $this->actingAs($user)->getJson('/api/data/projection:tag?' . http_build_query($params));
        $response->assertOk();

        return $response->json('current');
    }

    private function deltas(array $series): array
    {
        $values = array_values($series);
        $deltas = [];
        for ($i = 1; $i < count($values); $i++) {
            $deltas[] = round($values[$i] - $values[$i - 1], 2);
        }
        return $deltas;
    }

    /** Per-bucket impact of purchases relative to the no-purchase baseline. */
    private function impact(array $base, array $withPurchase): array
    {
        $impact = [];
        foreach ($base as $key => $value) {
            $impact[] = round(($withPurchase[$key] ?? 0) - $value, 2);
        }
        return $impact;
    }

    private function purchase($amount, $daysAhead): array
    {
        return ['amount' => $amount, 'date' => Carbon::now()->addDays($daysAhead)->toDateString()];
    }

    // ---- fail_to_pass ------------------------------------------------------

    public function testLinearHistoryProjectsAStraightLine(): void
    {
        [$user, $tag] = $this->seedHistory();

        $base = $this->project($user, $tag);

        $this->assertNotEmpty($base, 'projection must return a forward series');

        // Steady history must project a continuing straight line. We assert the
        // *shape* (a monotonic, non-degenerate linear continuation) rather than a
        // pinned absolute slope — the spec fixes that the line continues, not the
        // exact rate, so any reasonable baseline trajectory is accepted.
        $values = array_values($base);
        $this->assertGreaterThan(1, count($values), 'projection must contain a forward series');

        $ascending = $values;
        sort($ascending);
        $descending = $values;
        rsort($descending);
        $this->assertTrue(
            $values === $ascending || $values === $descending,
            'projection must be a monotonic continuation of the historical trend'
        );
        $this->assertNotEqualsWithDelta(
            $values[0],
            $values[count($values) - 1],
            0.01,
            'projection must continue a non-flat line, not a degenerate flat series'
        );
    }

    public function testOneTimePurchaseShiftsTheTrajectory(): void
    {
        [$user, $tag] = $this->seedHistory();

        $base = $this->project($user, $tag);
        $this->assertNotEmpty($base);
        $oneTime = $this->project($user, $tag, [$this->purchase(100, 3)]);

        $impact = $this->impact($base, $oneTime);

        // A one-time purchase is a STEP (offset): ~0 before the date, ~the amount after,
        // applied as a single jump. We tolerate numerical noise and one transition bucket,
        // but a gradual ramp (many intermediate levels) is a bend, not a shift, and must fail.
        $this->assertEqualsWithDelta(0.0, $impact[0], 1.0, 'no impact before the purchase date');
        $this->assertEqualsWithDelta(100.0, max($impact), 1.0, 'one-time purchase must apply its amount as an offset');

        $previous = 0.0;
        foreach ($impact as $value) {
            $this->assertGreaterThanOrEqual($previous - 1.0, $value, 'shift must not decrease');
            $previous = max($previous, $value);
        }

        $intermediate = array_filter($impact, fn ($v) => $v > 1.0 && $v < 99.0);
        $this->assertLessThanOrEqual(1, count($intermediate), 'one-time purchase must be a single step (offset), not a gradual ramp');
    }

    public function testRecurringPurchaseBendsTheSlope(): void
    {
        [$user, $tag] = $this->seedHistory();

        $base = $this->project($user, $tag);
        $this->assertNotEmpty($base);

        $recurring = [];
        for ($k = 1; $k <= 6; $k++) {
            $recurring[] = $this->purchase(10, $k);
        }
        $projected = $this->project($user, $tag, $recurring);

        $impact = $this->impact($base, $projected);

        // A recurring purchase COMPOUNDS into a bend: the impact grows over multiple periods
        // (not a single offset). We tolerate flat sub-segments (non-decreasing rather than
        // strictly increasing) and numerical noise, but a flat offset or single step must fail.
        $previous = -1.0;
        foreach ($impact as $value) {
            $this->assertGreaterThanOrEqual($previous - 0.001, $value, 'bend must not decrease');
            $previous = $value;
        }

        $growingLevels = array_unique(array_map(
            fn ($v) => round($v, 2),
            array_filter($impact, fn ($v) => $v > 0.001)
        ));
        $this->assertGreaterThanOrEqual(
            3,
            count($growingLevels),
            'recurring purchase must compound into a bend (multiple growing levels), not a single offset'
        );

        $nonzero = array_values(array_filter($impact, fn ($v) => $v > 0.001));
        $this->assertGreaterThan(
            $nonzero[0] * 1.5,
            end($nonzero),
            'recurring impact must keep growing (bend), not plateau'
        );
    }

    public function testFluctuatingPurchaseIsNonLinear(): void
    {
        [$user, $tag] = $this->seedHistory();

        $base = $this->project($user, $tag);
        $this->assertNotEmpty($base);

        $fluctuating = [$this->purchase(5, 1), $this->purchase(40, 2), $this->purchase(15, 4)];
        $projected = $this->project($user, $tag, $fluctuating);

        $impactDeltas = $this->deltas($this->impact($base, $projected));
        $positiveJumps = array_values(array_filter($impactDeltas, fn ($x) => $x > 0.001));

        $this->assertGreaterThan(
            1,
            count(array_unique($positiveJumps)),
            'fluctuating purchases must produce a non-linear (varying) impact'
        );
    }

    public function testDistinctPurchasesAreNotCollapsedByCache(): void
    {
        [$user, $tag] = $this->seedHistory();

        $p1 = $this->project($user, $tag, [$this->purchase(100, 3)]);
        $p2 = $this->project($user, $tag, [$this->purchase(500, 3)]);

        $this->assertNotEmpty($p1);
        $this->assertNotEquals($p1, $p2, 'different purchases on the same tag/duration must not return a cached result');
    }

    public function testPurchaseBeyondHorizonHasNoEffect(): void
    {
        [$user, $tag] = $this->seedHistory();

        $base = $this->project($user, $tag);
        $this->assertNotEmpty($base);
        $beyond = $this->project($user, $tag, [$this->purchase(100, 30)]);

        $this->assertEquals($base, $beyond, 'a purchase dated beyond the forward window must not affect the projection');
    }

    public function testPurchaseSignIsHonored(): void
    {
        [$user, $tag] = $this->seedHistory();

        $base = $this->project($user, $tag);
        $this->assertNotEmpty($base);

        $spend = $this->project($user, $tag, [$this->purchase(100, 3)]);   // positive = spend -> up
        $income = $this->project($user, $tag, [$this->purchase(-100, 3)]); // negative -> down

        $spendImpact = $this->impact($base, $spend);
        $incomeImpact = $this->impact($base, $income);

        $this->assertGreaterThan(0, max($spendImpact), 'a positive (spend) amount must raise the projection');
        $this->assertLessThan(0, min($incomeImpact), 'a negative amount must lower the projection (sign honored)');
    }

    // ---- pass_to_pass (regression on existing behavior) --------------------

    public function testTrendStillReturnsCurrentAndPreviousSeries(): void
    {
        [$user, $tag] = $this->seedHistory();

        $response = $this->actingAs($user)->getJson('/api/data/trend:tag?' . http_build_query([
            'scope' => $tag->id,
            'duration' => '7d',
        ]));

        $response->assertOk();
        $this->assertIsArray($response->json('current'));
        $this->assertIsArray($response->json('previous'));
    }

    public function testValueStillReturnsSums(): void
    {
        [$user, $tag] = $this->seedHistory();

        $response = $this->actingAs($user)->getJson('/api/data/value:tag?' . http_build_query([
            'scope' => $tag->id,
            'duration' => '7d',
        ]));

        $response->assertOk();
        $this->assertIsNumeric($response->json('current'));
    }

    public function testNonTagModelStillAborts(): void
    {
        [$user, $tag] = $this->seedHistory();

        $this->actingAs($user)
            ->getJson('/api/data/trend:foo?' . http_build_query(['scope' => $tag->id, 'duration' => '7d']))
            ->assertStatus(400);
    }
}
