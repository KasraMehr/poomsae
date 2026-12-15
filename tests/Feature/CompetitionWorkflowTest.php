<?php

namespace Tests\Feature;

use App\Actions\CompetitionConsole;
use App\Actions\CompetitionDisplay;
use App\Actions\CompetitionView;
use App\Actions\RunCompetition;
use App\Actions\SubmitScore;
use App\Models\AuditLog;
use App\Models\Bout;
use App\Models\Performance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\CreatesCompetition;
use Tests\TestCase;

class CompetitionWorkflowTest extends TestCase
{
    public function test_admin_can_move_an_unstarted_game_to_the_end_of_its_court_queue(): void
    {
        $fixture = $this->competition(5, 4);
        $this->schedule($fixture);
        $bout = Bout::orderBy('id')->firstOrFail();
        $url = route('operations.resolve', [$fixture['tournament'], $bout]);

        $this->actingAs($fixture['operator'])->post($url, [
            'decision_type' => 'reschedule', 'reason' => 'تغییر برنامه به تشخیص مسئول برگزاری',
        ])->assertForbidden();

        $this->actingAs($fixture['admin'])->post($url, [
            'decision_type' => 'reschedule', 'reason' => 'تغییر برنامه به تشخیص مسئول برگزاری',
        ])->assertSessionHasNoErrors();

        $this->assertSame('pending', $bout->fresh()->status);
        $this->assertSame(1, $bout->fresh()->sequence);
        $this->assertGreaterThan(1, $bout->fresh()->queue_sequence);
        $this->assertNull($bout->fresh()->winner_entry_id);
        $this->assertSame('تغییر برنامه: تغییر برنامه به تشخیص مسئول برگزاری', $bout->fresh()->resolution_reason);
        $this->assertSame(0, $bout->performances()->where('status', '!=', 'pending')->count());
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $bout->id, 'action' => 'bout.rescheduled']);
        $console = app(CompetitionConsole::class)->snapshot($fixture['tournament'], $fixture['admin']);
        $this->assertSame('pending', collect($console['courts'][0]['matches'])->firstWhere('id', $bout->id)['status']);
        $this->assertSame($bout->id, collect($console['courts'][0]['matches'])->last()['id']);
        $display = app(CompetitionDisplay::class)->snapshot($fixture['tournament'], $fixture['admin']);
        $this->assertNotSame($bout->id, $display['courts'][0]['previous_bout_id']);
    }

    public function test_walkover_releases_court_and_advancement_reaches_final(): void
    {
        $f = $this->competition(5, 4);
        $this->schedule($f);
        $first = Bout::orderBy('id')->firstOrFail();
        $p = $first->performances()->orderBy('id')->firstOrFail();
        $this->startScoring($f, $p);
        foreach (Bout::orderBy('id')->get() as $bout) {
            $winner = $bout->entries()->firstOrFail()->id;
            $this->actingAs($f['operator'])->post('/tournaments/'.$f['tournament']->id.'/bouts/'.$bout->id.'/resolve', [
                'decision_type' => 'walkover', 'confirmed' => true,
                'winner_entry_id' => $winner, 'reason' => 'انصراف ثبت‌شدهٔ طرف مقابل',
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertSame('cancelled', $p->fresh()->status);
        $this->assertDatabaseCount('results', 0);
        $this->schedule($f);
        $final = $f['category']->rounds()->orderByDesc('sequence')->firstOrFail();
        $this->assertSame(2, $final->sequence);
        $this->assertSame(1, $final->bouts()->count());
        $this->assertSame(2, $final->bouts()->firstOrFail()->entries()->count());
        $this->get('/tournaments/'.$f['tournament']->id)->assertOk();
        $display = User::factory()->create();
        $f['tournament']->users()->attach($display, ['role' => 'display']);
        $this->actingAs($display)->get('/tournaments/'.$f['tournament']->id.'/scoreboard')->assertOk();
    }

    public function test_operator_can_record_audited_scores_without_starting_a_game(): void
    {
        $fixture = $this->competition(5, 2);
        $this->schedule($fixture);
        $bout = Bout::firstOrFail();
        $entryIds = $bout->entries()->pluck('entries.id')->all();
        $url = route('operations.resolve', [$fixture['tournament'], $bout]);

        $this->actingAs($fixture['operator'])->post($url, [
            'decision_type' => 'administrative_score',
            'reason' => 'رأی رسمی مسئول برگزاری بدون اجرای رقابت',
            'scores' => [$entryIds[0] => '8.25', $entryIds[1] => '7.50'],
        ])->assertSessionHasNoErrors();

        $this->assertSame('completed', $bout->fresh()->status);
        $this->assertSame($entryIds[0], $bout->fresh()->winner_entry_id);
        $this->assertSame('8.250000', $bout->fresh()->administrative_scores[$entryIds[0]]);
        $this->assertSame(0, $bout->performances()->where('status', '!=', 'cancelled')->count());
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $bout->id, 'action' => 'bout.administrative_score']);
        $snapshot = app(CompetitionView::class)->snapshot($fixture['tournament'], $fixture['admin']);
        $this->assertSame('8.250000', $snapshot['categories'][0]['rounds'][0]['bouts'][0]['totals'][$entryIds[0]]);
        $this->actingAs($fixture['admin'])->get(route('scoreboard.export', $fixture['tournament']))->assertOk();
    }

    public function test_administrative_score_counts_in_round_robin_standings(): void
    {
        $fixture = $this->competition(3, 2, 'round_robin', 0);
        $this->schedule($fixture);
        $bout = Bout::orderBy('id')->firstOrFail();
        $entryId = $bout->entries()->firstOrFail()->id;

        $this->actingAs($fixture['operator'])->post(route('operations.resolve', [$fixture['tournament'], $bout]), [
            'decision_type' => 'administrative_score',
            'reason' => 'رأی رسمی برای این اجرای انجام‌نشده',
            'scores' => [$entryId => '9.25'],
        ])->assertSessionHasNoErrors();

        $snapshot = app(CompetitionView::class)->snapshot($fixture['tournament'], $fixture['admin']);
        $standing = collect($snapshot['categories'][0]['standings'])->firstWhere('id', $entryId);
        $this->assertSame('9.250000', $standing['score']);
        $this->assertNull($bout->fresh()->winner_entry_id);
    }

    public function test_administrative_score_rejects_out_of_range_or_tied_results(): void
    {
        $fixture = $this->competition(3, 2, 'knockout', 0);
        $this->schedule($fixture);
        $bout = Bout::firstOrFail();
        $entryIds = $bout->entries()->pluck('entries.id')->all();
        $url = route('operations.resolve', [$fixture['tournament'], $bout]);
        $base = ['decision_type' => 'administrative_score', 'reason' => 'رأی رسمی مسئول برگزاری بدون اجرا'];

        $this->actingAs($fixture['operator'])->post($url, [
            ...$base, 'scores' => [$entryIds[0] => '21', $entryIds[1] => '7'],
        ])->assertSessionHasErrors('operation');
        $this->post($url, [
            ...$base, 'scores' => [$entryIds[0] => '8', $entryIds[1] => '8'],
        ])->assertSessionHasErrors('operation');
        $this->assertSame('pending', $bout->fresh()->status);
        $this->assertNull($bout->fresh()->administrative_scores);
    }

    public function test_category_and_member_setup_are_available_through_authorized_http_forms(): void
    {
        $f = $this->competition();
        $this->actingAs($f['admin'])->post('/tournaments/'.$f['tournament']->id.'/members', [
            'name' => 'داور جدید', 'email' => 'new-judge@example.test', 'password' => 'Long-Pilot-Password-2026', 'role' => 'judge',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('users', ['email' => 'new-judge@example.test', 'is_admin' => false]);
        $this->post('/tournaments/'.$f['tournament']->id.'/categories', [
            'name' => 'رده دوم', 'gender' => 'female', 'minimum_age' => 12, 'maximum_age' => 20, 'format' => 'round_robin', 'performance_order' => 'phased',
            'judge_count' => 7, 'accuracy_max' => 400, 'discard_each_end' => 1, 'rules_acknowledged' => true,
            'form_names' => ['فرم سوم', 'فرم چهارم'],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('categories', ['name' => 'رده دوم', 'judge_count' => '7', 'performance_order' => 'phased']);
    }

    public function test_existing_judge_can_be_selected_for_another_tournament_without_email_or_password(): void
    {
        $first = $this->competition();
        $judge = $first['judges'][0];
        $second = $this->competition();

        $this->actingAs($second['admin'])->get(route('tournaments.setup', $second['tournament']))
            ->assertOk()->assertSee($judge->email);

        $this->post(route('operations.member', $second['tournament']), [
            'user_id' => $judge->id, 'role' => 'judge',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('tournament_user', [
            'tournament_id' => $second['tournament']->id, 'user_id' => $judge->id, 'role' => 'judge',
        ]);
    }

    public function test_manager_can_edit_a_member_and_remove_only_the_tournament_access(): void
    {
        $fixture = $this->competition();
        $member = User::factory()->create();
        $fixture['tournament']->users()->attach($member, ['role' => 'display']);
        $base = '/tournaments/'.$fixture['tournament']->id.'/members/'.$member->id;

        $this->actingAs($fixture['admin'])->put($base, [
            'name' => 'نمایشگر اصلاح‌شده', 'email' => 'updated-display@example.test', 'role' => 'judge',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $member->id, 'name' => 'نمایشگر اصلاح‌شده', 'email' => 'updated-display@example.test']);
        $this->assertDatabaseHas('tournament_user', ['tournament_id' => $fixture['tournament']->id, 'user_id' => $member->id, 'role' => 'judge']);

        $this->delete($base)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('tournament_user', ['tournament_id' => $fixture['tournament']->id, 'user_id' => $member->id]);
        $this->assertDatabaseHas('users', ['id' => $member->id]);
        $this->actingAs($member)->get(route('judging.index', $fixture['tournament']))->assertForbidden();
    }

    public function test_existing_account_can_join_by_email_without_reentering_name_or_password(): void
    {
        $first = $this->competition();
        $second = $this->competition();
        $judge = $first['judges'][0];

        $this->actingAs($second['admin'])->post(route('operations.member', $second['tournament']), [
            'email' => $judge->email, 'role' => 'judge',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('tournament_user', ['tournament_id' => $second['tournament']->id, 'user_id' => $judge->id, 'role' => 'judge']);
        $this->assertSame($judge->name, $judge->fresh()->name);
    }

    public function test_manager_can_create_selected_age_categories_in_one_request_without_duplicates(): void
    {
        $fixture = $this->competition();
        $url = route('operations.categories.bulk', $fixture['tournament']);
        $payload = [
            'age_category_ids' => ['recognized_individual_12_14', 'freestyle_pair_over_18'],
            'genders' => ['male', 'female'], 'format' => 'round_robin', 'judge_count' => 5,
            'discard_each_end' => 1, 'execution_mode' => 'alternating', 'performance_order' => 'phased',
            'planned_round_count' => 2, 'form_draw_timing' => 'morning', 'form_draw_time' => '08:00',
            'rules_acknowledged' => true,
        ];

        $this->actingAs($fixture['admin'])->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertSame(5, $fixture['tournament']->categories()->count());
        $this->assertDatabaseHas('categories', ['tournament_id' => $fixture['tournament']->id, 'name' => 'نونهالان (۱۲ الی ۱۴ سال) · آقایان', 'format' => 'round_robin']);
        $this->assertDatabaseHas('categories', ['tournament_id' => $fixture['tournament']->id, 'name' => 'تیمی ابداعی دو نفره بالای ۱۸ سال · بانوان', 'discipline' => 'freestyle']);
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertSame(5, $fixture['tournament']->categories()->count());
    }

    public function test_member_changes_cannot_cross_tournaments_or_remove_an_assigned_judge(): void
    {
        $first = $this->competition();
        $second = $this->competition();
        $judge = $first['judges'][0];
        $this->actingAs($second['admin'])->delete(route('operations.member.remove', [$second['tournament'], $judge]))->assertNotFound();

        $this->schedule($first);
        $this->actingAs($first['admin'])->delete(route('operations.member.remove', [$first['tournament'], $judge]))
            ->assertSessionHasErrors('operation');
        $this->assertDatabaseHas('tournament_user', ['tournament_id' => $first['tournament']->id, 'user_id' => $judge->id, 'role' => 'judge']);

        $this->actingAs(User::factory()->create())->put(route('operations.member.update', [$first['tournament'], $judge]), [
            'name' => 'تغییر غیرمجاز', 'email' => $judge->email, 'role' => 'judge',
        ])->assertForbidden();
        $this->assertNotSame('تغییر غیرمجاز', $judge->fresh()->name);
    }

    public function test_bulk_setup_accepts_every_defined_age_category_for_both_genders(): void
    {
        $fixture = $this->competition();

        $this->actingAs($fixture['admin'])->post(route('operations.categories.bulk', $fixture['tournament']), [
            'age_category_ids' => array_keys(config('poomsae.age_categories')),
            'genders' => ['male', 'female'], 'format' => 'knockout', 'judge_count' => 5,
            'discard_each_end' => 1, 'execution_mode' => 'alternating', 'performance_order' => 'consecutive',
            'planned_round_count' => 1, 'form_draw_timing' => 'morning', 'form_draw_time' => '08:00',
            'rules_acknowledged' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1 + count(config('poomsae.age_categories')) * 2, $fixture['tournament']->categories()->count());
    }

    use CreatesCompetition,RefreshDatabase;

    public function test_full_five_judge_competition_finishes_and_exports_results(): void
    {
        $f = $this->competition();
        $this->schedule($f);
        $bout = Bout::firstOrFail();
        $winner = $bout->entries()->firstOrFail()->id;
        foreach ($bout->performances()->orderBy('form_number')->orderBy('id')->get() as $performance) {
            $this->startScoring($f, $performance);
            $this->scoreAll($f, $performance, '2.50', $performance->entry_id === $winner ? '6.00' : '5.00');
            $this->actingAs($f['operator'])->post('/tournaments/'.$f['tournament']->id.'/performances/'.$performance->id.'/command', [
                'command' => 'approve', 'expected_version' => $performance->fresh()->version,
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertSame($winner, $bout->fresh()->winner_entry_id);
        $this->assertSame('completed', $bout->fresh()->status);
        $this->actingAs($f['admin'])->post('/tournaments/'.$f['tournament']->id.'/complete')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('completed', $f['tournament']->fresh()->status);
        $this->actingAs($f['operator'])->get('/tournaments/'.$f['tournament']->id)->assertOk();
        $response = $this->actingAs($f['admin'])->get('/tournaments/'.$f['tournament']->id.'/results.csv')->assertOk()->assertDownload('tournament-'.$f['tournament']->id.'-results.csv');
        $lines = collect(preg_split('/\R/u', $response->streamedContent()))->filter()->values();
        $this->assertStringStartsWith("\xEF\xBB\xBFردیف,", $lines[0]);
        $this->assertSame([
            'ردیف', 'رده', 'شیوه برگزاری', 'مرحله', 'شماره رقابت', 'زمین', 'ورزشکار / تیم', 'باشگاه',
            'فرم اول', 'نمره فرم اول', 'فرم دوم', 'نمره فرم دوم', 'امتیاز نهایی', 'رتبه', 'وضعیت نتیجه', 'دلیل تعیین نتیجه',
        ], str_getcsv(substr($lines[0], 3), ',', '"', ''));
        $this->assertCount(3, $lines);
        $rows = $lines->slice(1)->map(fn (string $line): array => str_getcsv($line, ',', '"', ''))->keyBy(6);
        $winnerName = $bout->entries()->findOrFail($winner)->display_name;
        $this->assertSame(['فرم اول', '8.500000', 'فرم دوم', '8.500000', '17.000000'], array_slice($rows[$winnerName], 8, 5));
        $this->assertSame('برنده', $rows[$winnerName][14]);
        $this->assertSame('بازنده', $rows->first(fn (array $row): bool => $row[6] !== $winnerName)[14]);
        $this->assertDatabaseCount('results', 4);
        $this->assertDatabaseCount('score_revisions', 20);
    }

    public function test_seven_judge_scores_are_required_and_retry_is_idempotent(): void
    {
        $f = $this->competition(7);
        $this->schedule($f);
        $p = Performance::firstOrFail();
        $this->startScoring($f, $p);
        $data = ['request_id' => (string) Str::uuid(), 'expected_version' => $p->fresh()->version, 'expected_revision' => 0, ...$this->detailedScoreInput('2.50', '6.00')];
        $submit = app(SubmitScore::class);
        $first = $submit->handle($f['judges'][0], $f['tournament'], $p, $data);
        $this->assertSame($first, $submit->handle($f['judges'][0], $f['tournament'], $p, $data));
        $this->assertDatabaseCount('score_revisions', 1);
        $this->actingAs($f['operator'])->post('/tournaments/'.$f['tournament']->id.'/performances/'.$p->id.'/command', ['command' => 'approve', 'expected_version' => $p->fresh()->version])->assertSessionHasErrors('operation');
        foreach ($f['judges']->skip(1) as $judge) {
            $submit->handle($judge, $f['tournament'], $p, [...$data, 'request_id' => (string) Str::uuid()]);
        }
        app(RunCompetition::class)->command($f['admin'], $f['tournament'], $p, ['command' => 'approve', 'expected_version' => $p->fresh()->version]);
        $this->assertSame('8.500000', $p->result()->firstOrFail()->score);
    }

    public function test_two_scores_from_each_end_are_applied_to_a_seven_judge_result(): void
    {
        $fixture = $this->competition(7, 2, 'knockout', 2);
        $this->schedule($fixture);
        $performance = Performance::firstOrFail();
        $this->startScoring($fixture, $performance);
        $accuracy = ['1.00', '1.50', '2.00', '2.50', '2.80', '2.90', '3.00'];
        $presentation = ['6.00', '5.50', '5.00', '4.50', '4.00', '3.50', '3.00'];

        foreach ($fixture['judges'] as $seat => $judge) {
            app(SubmitScore::class)->handle($judge, $fixture['tournament'], $performance, [
                'request_id' => (string) Str::uuid(),
                'expected_version' => $performance->fresh()->version,
                'expected_revision' => 0,
                ...$this->detailedScoreInput($accuracy[$seat], $presentation[$seat]),
            ]);
        }

        app(RunCompetition::class)->command($fixture['admin'], $fixture['tournament'], $performance, [
            'command' => 'approve', 'expected_version' => $performance->fresh()->version,
        ]);

        $result = $performance->result()->firstOrFail();
        $this->assertSame('6.933333', $result->score);
        $this->assertSame(2, $result->calculation_snapshot['rules']['discard_each_end']);
        $this->assertSame([200, 250, 280], $result->calculation_snapshot['components']['accuracy']['kept_hundredths']);
    }

    public function test_category_setup_rejects_two_discarded_scores_with_five_judges(): void
    {
        $fixture = $this->competition();
        $data = [
            'name' => 'رده دوم', 'gender' => 'male', 'minimum_age' => 10, 'maximum_age' => 40,
            'format' => 'knockout', 'execution_mode' => 'simultaneous', 'accuracy_max' => 400, 'discard_each_end' => 2,
            'rules_acknowledged' => true, 'form_names' => ['فرم سوم', 'فرم چهارم'],
        ];

        $this->actingAs($fixture['admin'])->post('/tournaments/'.$fixture['tournament']->id.'/categories', [
            ...$data, 'judge_count' => 5,
        ])->assertSessionHasErrors('discard_each_end');

        $this->post('/tournaments/'.$fixture['tournament']->id.'/categories', [
            ...$data, 'judge_count' => 7,
        ])->assertSessionHasNoErrors();

        $category = $fixture['tournament']->categories()->where('name', 'رده دوم')->firstOrFail();
        $this->assertSame(2, $category->scoringRuleSet->definition['discard_each_end']);
        $this->assertSame('simultaneous', $category->execution_mode);
    }

    public function test_knockout_byes_do_not_create_phantom_performances(): void
    {
        $f = $this->competition(5, 5);
        $this->schedule($f);
        $this->assertDatabaseCount('bouts', 4);
        $this->assertSame(3, Bout::where('status', 'completed')->whereNotNull('winner_entry_id')->count());
        $this->assertDatabaseCount('performances', 4);
        $this->assertDatabaseCount('draws', 1);
    }

    public function test_round_robin_schedules_two_forms_per_athlete(): void
    {
        $f = $this->competition(5, 4, 'round_robin');
        $this->schedule($f);
        $this->assertDatabaseCount('bouts', 4);
        $this->assertDatabaseCount('performances', 8);
        $this->assertTrue(Bout::with('entries')->get()->every(fn ($bout) => $bout->entries->count() === 1 && $bout->performances()->count() === 2));
    }

    public function test_round_robin_phased_execution_ranks_athletes_by_two_approved_forms(): void
    {
        $fixture = $this->competition(5, 3, 'round_robin');
        $fixture['category']->update(['performance_order' => 'phased']);
        $this->schedule($fixture);
        $performances = Performance::query()->orderBy('form_number')->orderBy('id')->get();
        $firstSecondForm = $performances->firstWhere('form_number', 2);
        $this->actingAs($fixture['operator'])->post('/tournaments/'.$fixture['tournament']->id.'/performances/'.$firstSecondForm->id.'/command', [
            'command' => 'start', 'expected_version' => $firstSecondForm->version,
        ])->assertSessionHasErrors('operation');

        $highestEntryId = $fixture['category']->entries()->orderByDesc('id')->firstOrFail()->id;
        foreach ($performances as $performance) {
            $this->startScoring($fixture, $performance);
            $this->scoreAll($fixture, $performance, '2.50', $performance->entry_id === $highestEntryId ? '6.00' : '5.00');
            app(RunCompetition::class)->command($fixture['admin'], $fixture['tournament'], $performance, [
                'command' => 'approve', 'expected_version' => $performance->fresh()->version,
            ]);
        }

        $round = $fixture['category']->rounds()->firstOrFail();
        $this->assertSame('completed', $round->fresh()->status);
        $this->assertNull(Bout::firstOrFail()->winner_entry_id);
        $standings = app(CompetitionView::class)->snapshot($fixture['tournament'], $fixture['admin'])['categories'][0]['standings'];
        $this->assertSame($highestEntryId, $standings[0]['id']);
        $this->assertSame('17.000000', $standings[0]['score']);
        $this->assertSame(2, $standings[1]['rank']);
        $this->assertSame(2, $standings[2]['rank']);
        app(RunCompetition::class)->complete($fixture['admin'], $fixture['tournament']);
        $this->assertSame('completed', $fixture['tournament']->fresh()->status);
    }

    public function test_round_robin_consecutive_execution_finishes_both_forms_before_next_athlete(): void
    {
        $fixture = $this->competition(5, 2, 'round_robin');
        $this->schedule($fixture);
        $firstBout = Bout::orderBy('sequence')->firstOrFail();
        $nextBout = Bout::orderBy('sequence')->skip(1)->firstOrFail();
        $firstForm = $firstBout->performances()->where('form_number', 1)->firstOrFail();
        $nextAthleteFirstForm = $nextBout->performances()->where('form_number', 1)->firstOrFail();

        $this->startScoring($fixture, $firstForm);
        $this->scoreAll($fixture, $firstForm);
        app(RunCompetition::class)->command($fixture['admin'], $fixture['tournament'], $firstForm, [
            'command' => 'approve', 'expected_version' => $firstForm->fresh()->version,
        ]);
        $this->actingAs($fixture['operator'])->post('/tournaments/'.$fixture['tournament']->id.'/performances/'.$nextAthleteFirstForm->id.'/command', [
            'command' => 'start', 'expected_version' => $nextAthleteFirstForm->version,
        ])->assertSessionHasErrors('operation');
    }

    public function test_round_robin_uses_all_judges_mean_to_break_equal_published_scores(): void
    {
        $fixture = $this->competition(5, 2, 'round_robin');
        $this->schedule($fixture);
        $bouts = $fixture['category']->rounds()->firstOrFail()->bouts()->with('performances')->orderBy('sequence')->get();
        $favoredEntryId = $bouts->last()->entries()->firstOrFail()->id;

        foreach ($bouts as $bout) {
            foreach ($bout->performances->sortBy('form_number') as $performance) {
                $this->startScoring($fixture, $performance);
                $presentations = $performance->entry_id === $favoredEntryId
                    ? ['5.00', '5.00', '5.00', '5.00', '6.00']
                    : ['4.00', '5.00', '5.00', '5.00', '6.00'];

                foreach ($fixture['judges'] as $seat => $judge) {
                    app(SubmitScore::class)->handle($judge, $fixture['tournament'], $performance, [
                        'request_id' => (string) Str::uuid(),
                        'expected_version' => $performance->fresh()->version,
                        'expected_revision' => 0,
                        ...$this->detailedScoreInput('2.50', $presentations[$seat]),
                    ]);
                }

                app(RunCompetition::class)->command($fixture['admin'], $fixture['tournament'], $performance, [
                    'command' => 'approve', 'expected_version' => $performance->fresh()->version,
                ]);
            }
        }

        $standings = app(CompetitionView::class)->snapshot($fixture['tournament'], $fixture['admin'])['categories'][0]['standings'];

        $this->assertSame($favoredEntryId, $standings[0]['id']);
        $this->assertSame(1, $standings[0]['rank']);
        $this->assertSame('15.000000', $standings[0]['score']);
        $this->assertSame('15.400000', $standings[0]['tie_break_score']);
        $this->assertSame(2, $standings[1]['rank']);
        $this->assertSame('15.000000', $standings[1]['score']);
        $this->assertSame('15.000000', $standings[1]['tie_break_score']);
    }

    public function test_knockout_simultaneous_starts_and_finishes_each_pair_of_forms_together(): void
    {
        $fixture = $this->competition();
        $fixture['category']->update(['execution_mode' => 'simultaneous']);
        $this->schedule($fixture);
        $bout = Bout::firstOrFail();
        $runner = app(RunCompetition::class);
        $firstForms = $bout->performances()->where('form_number', 1)->orderBy('id')->get();
        $secondForms = $bout->performances()->where('form_number', 2)->orderBy('id')->get();

        $runner->command($fixture['admin'], $fixture['tournament'], $firstForms[0], ['command' => 'start', 'expected_version' => 1]);
        $this->assertSame(['running'], $firstForms->map(fn ($performance) => $performance->fresh()->status)->unique()->values()->all());
        $runner->command($fixture['admin'], $fixture['tournament'], $firstForms[0], ['command' => 'finish', 'expected_version' => 2]);
        $this->assertSame(['scoring'], $firstForms->map(fn ($performance) => $performance->fresh()->status)->unique()->values()->all());

        foreach ($firstForms as $performance) {
            $this->scoreAll($fixture, $performance, '2.50', $performance->id === $firstForms[0]->id ? '6.00' : '5.00');
            $runner->command($fixture['admin'], $fixture['tournament'], $performance, ['command' => 'approve', 'expected_version' => $performance->fresh()->version]);
        }
        $runner->command($fixture['admin'], $fixture['tournament'], $secondForms[0], ['command' => 'start', 'expected_version' => 1]);
        $runner->command($fixture['admin'], $fixture['tournament'], $secondForms[0], ['command' => 'finish', 'expected_version' => 2]);
        foreach ($secondForms as $performance) {
            $this->scoreAll($fixture, $performance, '2.50', $performance->entry_id === $firstForms[0]->entry_id ? '6.00' : '5.00');
            $runner->command($fixture['admin'], $fixture['tournament'], $performance, ['command' => 'approve', 'expected_version' => $performance->fresh()->version]);
        }

        $this->assertSame('completed', $bout->fresh()->status);
        $this->assertSame($firstForms[0]->entry_id, $bout->fresh()->winner_entry_id);
    }

    public function test_equal_final_scores_require_a_recorded_operator_decision(): void
    {
        $f = $this->competition();
        $this->schedule($f);
        foreach (Performance::orderBy('form_number')->orderBy('id')->get() as $p) {
            $this->startScoring($f, $p);
            $this->scoreAll($f, $p);
            app(RunCompetition::class)->command($f['admin'], $f['tournament'], $p, ['command' => 'approve', 'expected_version' => $p->fresh()->version]);
        }
        $bout = Bout::firstOrFail();
        $this->assertNull($bout->winner_entry_id);
        $this->assertSame('running', $bout->status);
        $winner = $bout->entries()->firstOrFail()->id;
        $this->actingAs($f['operator'])->post('/tournaments/'.$f['tournament']->id.'/bouts/'.$bout->id.'/resolve', ['winner_entry_id' => $winner, 'reason' => 'تصمیم سرداور طبق آیین‌نامه رویداد'])->assertSessionHasNoErrors();
        $this->assertSame($winner, $bout->fresh()->winner_entry_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bout.tie_resolved', 'subject_id' => $bout->id]);
    }

    public function test_presentation_score_breaks_a_tie_before_restoring_judges_scores(): void
    {
        $fixture = $this->competition();
        $this->schedule($fixture);
        $bout = Bout::firstOrFail();
        $favoredEntryId = $bout->entries()->pluck('entries.id')[1];

        // Total score = 7.50 for both athletes
        // Favored athlete: accuracy = 2.40, presentation = 5.10 => total = 7.50
        // Other athlete: accuracy = 2.60, presentation = 4.90 => total = 7.50
        foreach ($bout->performances()->orderBy('form_number')->orderBy('id')->get() as $performance) {
            $this->startScoring($fixture, $performance);
            $accuracy = $performance->entry_id === $favoredEntryId ? '2.40' : '2.60';
            $presentation = $performance->entry_id === $favoredEntryId ? '5.10' : '4.90';

            foreach ($fixture['judges'] as $judge) {
                app(SubmitScore::class)->handle($judge, $fixture['tournament'], $performance, [
                    'request_id' => (string) Str::uuid(),
                    'expected_version' => $performance->fresh()->version,
                    'expected_revision' => 0,
                    ...$this->detailedScoreInput($accuracy, $presentation),
                ]);
            }

            app(RunCompetition::class)->command($fixture['admin'], $fixture['tournament'], $performance, [
                'command' => 'approve', 'expected_version' => $performance->fresh()->version,
            ]);
        }

        $this->assertSame($favoredEntryId, $bout->fresh()->winner_entry_id);
        $this->assertSame('completed', $bout->fresh()->status);
        $this->assertSame('بالاتر بودن نمرهٔ اجرا در شرایط تساوی', $bout->fresh()->resolution_reason);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bout.tie_break_resolved', 'subject_id' => $bout->id]);
        $log = AuditLog::where('action', 'bout.tie_break_resolved')->where('subject_id', $bout->id)->firstOrFail();
        $this->assertSame('presentation', $log->after['tie_break_type']);
    }

    public function test_restored_judge_mean_breaks_a_tie_when_presentation_scores_are_also_equal(): void
    {
        $fixture = $this->competition();
        $this->schedule($fixture);
        $bout = Bout::firstOrFail();
        $favoredEntryId = $bout->entries()->pluck('entries.id')[1];

        foreach ($bout->performances()->orderBy('form_number')->orderBy('id')->get() as $performance) {
            $this->startScoring($fixture, $performance);
            $presentations = $performance->entry_id === $favoredEntryId
                ? ['5.00', '5.00', '5.00', '5.00', '6.00']
                : ['4.00', '5.00', '5.00', '5.00', '6.00'];

            foreach ($fixture['judges'] as $seat => $judge) {
                app(SubmitScore::class)->handle($judge, $fixture['tournament'], $performance, [
                    'request_id' => (string) Str::uuid(),
                    'expected_version' => $performance->fresh()->version,
                    'expected_revision' => 0,
                    ...$this->detailedScoreInput('2.50', $presentations[$seat]),
                ]);
            }

            app(RunCompetition::class)->command($fixture['admin'], $fixture['tournament'], $performance, [
                'command' => 'approve', 'expected_version' => $performance->fresh()->version,
            ]);
        }

        $this->assertSame($favoredEntryId, $bout->fresh()->winner_entry_id);
        $this->assertSame('completed', $bout->fresh()->status);
        $this->assertSame('میانگین همهٔ نمره‌های داوران با بازگرداندن کمینه و بیشینه', $bout->fresh()->resolution_reason);
        $this->assertDatabaseCount('results', 4);
        $this->assertSame(['7.500000'], $bout->performances()->with('result')->get()->pluck('result.score')->unique()->values()->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'bout.tie_break_resolved', 'subject_id' => $bout->id]);
        $log = AuditLog::where('action', 'bout.tie_break_resolved')->where('subject_id', $bout->id)->firstOrFail();
        $this->assertSame('restored_mean', $log->after['tie_break_type']);
        $comparison = $log->after['restored_mean_totals_micros'];
        $this->assertSame(15400000, $comparison[$favoredEntryId]);
        $this->assertSame(15000000, $comparison[$bout->entries()->where('entries.id', '!=', $favoredEntryId)->firstOrFail()->id]);
    }

    public function test_correction_requires_revision_and_is_audited(): void
    {
        $f = $this->competition();
        $this->schedule($f);
        $p = Performance::firstOrFail();
        $this->startScoring($f, $p);
        $data = ['request_id' => (string) Str::uuid(), 'expected_version' => $p->fresh()->version, 'expected_revision' => 0, ...$this->detailedScoreInput('2.50', '6.00')];
        $submit = app(SubmitScore::class);
        $submit->handle($f['judges'][0], $f['tournament'], $p, $data);
        $this->actingAs($f['judges'][0])->post('/tournaments/'.$f['tournament']->id.'/performances/'.$p->id.'/scores', [...$data, 'request_id' => (string) Str::uuid(), 'expected_revision' => 1, ...$this->detailedScoreInput('2.50', '5.50'), 'reason' => 'اصلاح اشتباه ورود نمره'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('score_revisions', 2);
        $this->assertDatabaseHas('score_components', ['criterion' => 'presentation', 'value_hundredths' => 550]);
    }
}
