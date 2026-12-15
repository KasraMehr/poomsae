<script setup>
import { computed } from "vue";
import { useForm } from "@inertiajs/vue3";
import FormErrors from "../../Shared/Components/FormErrors.vue";
import CheckboxField from "../../Shared/Components/CheckboxField.vue";
import ScoreCorrectionForm from "./ScoreCorrectionForm.vue";
import PerformanceTiming from "./PerformanceTiming.vue";
import { restRemaining, usePerformanceClock } from "../../Shared/Composables/usePerformanceTiming";
const props = defineProps({
    bout: Object,
    round: Object,
    category: Object,
    tournament: Object,
    base: String,
    canOperate: Boolean,
    canCancel: { type: Boolean, default: false },
    theme: { type: String, default: "light" },
});
const action = useForm({ command: "", expected_version: 1 });
const resolution = useForm({ winner_entry_id: "", reason: "" });
const walkover = useForm({
    winner_entry_id: "",
    reason: "",
    decision_type: "walkover",
    confirmed: false,
});
const reschedule = useForm({ reason: "", decision_type: "reschedule" });
const rescheduleBout = () => reschedule.post(props.base + "/bouts/" + props.bout.id + "/resolve", { preserveScroll: true });
const administrativeScore = useForm({
    reason: "",
    decision_type: "administrative_score",
    scores: Object.fromEntries(props.bout.entries.map((entry) => [entry.id, ""])),
});
const submitAdministrativeScore = () => administrativeScore.post(props.base + "/bouts/" + props.bout.id + "/resolve", { preserveScroll: true });
const maximumAdministrativeScore = computed(() => props.category.rules?.aggregation === "sum_two_forms" ? 20 : 10);
const now = usePerformanceClock(() => props.bout.performances[0]?.server_now);
// Calculate shared rest time for simultaneous knockout performances.
const restFor = (performance) =>
    Math.max(
        ...props.bout.performances
            .filter(
                (item) =>
                    item.id === performance.id ||
                    (props.category.format === "knockout" &&
                        props.category.execution_mode === "simultaneous" &&
                        item.form_number === performance.form_number),
            )
            .map((item) => restRemaining(item, now.value)),
    );
// Preserve the direct version's singleton walkover resolution behavior.
const submitWalkover = () => {
    if (props.bout.entries.length === 1) {
        walkover.winner_entry_id = null;
    }
    walkover.decision_type = "walkover";
    walkover.post(props.base + "/bouts/" + props.bout.id + "/resolve", {
        preserveScroll: true,
    });
};
const command = (performance, value) => {
    action.command = value;
    action.expected_version = performance.version;
    action.post(props.base + "/performances/" + performance.id + "/command", {
        preserveScroll: true,
    });
};
const entryName = (id) =>
    props.bout.entries.find((e) => e.id === id)?.name || "—";
const rawScore = (values, method) =>
    method === "single_score_v1"
        ? (values.accuracy / 100).toFixed(2)
        : `Accuracy ${(values.accuracy / 100).toFixed(2)} + presentation ${(values.presentation / 100).toFixed(2)}`;
const orderedPerformances = computed(() =>
    [...props.bout.performances].sort((a, b) =>
        props.category.format === "knockout"
            ? a.form_number - b.form_number || a.id - b.id
            : a.id - b.id,
    ),
);
// Gate starts using the tournament's configured performance sequence.
const nextPerformanceId = computed(() => {
    const performances = props.category.score_based
        ? props.round.bouts
              .filter((bout) => bout.court_id === props.bout.court_id)
              .flatMap((bout) =>
                  bout.performances.map((performance) => ({
                      ...performance,
                      bout_sequence: bout.queue_sequence,
                  })),
              )
        : props.bout.performances.map((performance) => ({
              ...performance,
              bout_sequence: props.bout.queue_sequence,
          }));
    performances.sort((a, b) =>
        props.category.score_based &&
        props.category.performance_order === "phased"
            ? a.form_number - b.form_number ||
              a.bout_sequence - b.bout_sequence ||
              a.id - b.id
            : props.category.score_based
              ? a.bout_sequence - b.bout_sequence ||
                a.form_number - b.form_number ||
                a.id - b.id
              : a.form_number - b.form_number || a.id - b.id,
    );
    return performances.find(
        (performance) => !["approved", "cancelled"].includes(performance.status),
    )?.id;
});
const labels = {
    pending: "Pending",
    running: "Running",
    scoring: "Scoring",
    approved: "Approved and published",
    cancelled: "Cancelled",
    completed: "Completed",
};
const fmt = (value) =>
    value === null || value === undefined
        ? "—"
        : Number(value).toLocaleString("en-US", {
              minimumFractionDigits: 3,
              maximumFractionDigits: 6,
          });

const dark = computed(() => props.theme === "dark");
const themeClasses = computed(() =>
    dark.value
        ? {
              panel: "border-[#2a4055] bg-[#101e2d]",
              eyebrow: "text-[#55cfc8]",
              chung: "text-[#50a8ff]",
              hong: "text-[#ff6972]",
              subtle: "text-[#8da0b5]",
          }
        : {
              panel: "border-[#e0e7d9] bg-white",
              eyebrow: "text-[#578678]",
              chung: "text-[#3978b5]",
              hong: "text-[#b75854]",
              subtle: "text-[#7c8984]",
          },
);
const badgeClass = (status) => {
    if (status === "running")
        return dark.value
            ? "bg-[#123c34] text-[#59deb3]"
            : "bg-[#dcefe1] text-[#2a7851]";
    if (status === "scoring")
        return dark.value
            ? "bg-[#4a3b13] text-[#f5d56f]"
            : "bg-[#f4e8ba] text-[#927020]";
    if (status === "approved" || status === "completed")
        return "bg-[#dfece1] text-[#416951]";
    return dark.value
        ? "bg-[#1b2b3c] text-[#adc0d2]"
        : "bg-[#f2f4ed] text-[#81896b]";
};
const perfClass = (status) => {
    if (status === "scoring")
        return dark.value
            ? "border-[#6a5924] bg-[#25220f]"
            : "border-[#d7bd7a] bg-[#fffcf1]";
    if (status === "running")
        return dark.value
            ? "border-[#23384c] bg-[#0a1522]"
            : "border-[#72aa8a] bg-[#f0f7ee]";
    return dark.value
        ? "border-[#23384c] bg-[#0a1522]"
        : "border-[#e6eadf] bg-[#fafcf7]";
};
const btnBase =
    "inline-flex items-center justify-center rounded-lg disabled:cursor-wait disabled:opacity-55";
const btnSize = "min-h-11 px-[22px] py-[11px] text-[13px]";
const btnSmall = "min-h-[34px] px-3 py-1.5 text-[11px]";
const btnPrimary = computed(() =>
    dark.value
        ? "bg-[#09b5b0] font-bold text-[#031316] shadow-[0_7px_22px_#00a9a42e] hover:bg-[#30d0ca]"
        : "bg-[#286957] text-white hover:bg-[#1b5142]",
);
const btnSecondary = computed(() =>
    dark.value
        ? "border border-[#263b51] bg-[#132235] text-[#b8c9da]"
        : "bg-[#e8eee7] text-[#42664f]",
);
const badgeBase = "inline-block rounded-[5px] px-[9px] py-[3px] text-[10px]";
</script>
<template>
    <article
        class="mb-5 rounded-xl border p-6 max-[500px]:p-[17px]"
        :class="themeClasses.panel"
    >
        <p
            v-if="round.advancement_review_required && bout.sequence === 1"
            class="mb-4 rounded-lg border border-[#d7bd7a] bg-[#fffcf1] px-4 py-3 text-xs text-[#927020]"
        >
            Review required: correcting the previous stage changed the advancing athlete. This started stage and its results remain unchanged.
        </p>
        <div
            class="mb-5 flex items-center justify-between gap-[15px] max-[850px]:flex-col max-[850px]:items-start"
        >
            <div>
                <span class="mb-2 block text-xs" :class="themeClasses.eyebrow"
                    >{{
                        category.score_based ? "performance" : "match"
                    }} {{ bout.sequence }} ·
                    {{
                        tournament.courts.find((c) => c.id === bout.court_id)
                            ?.name
                    }}</span
                >
                <h3>
                    <span v-for="(entry, index) in bout.entries" :key="entry.id"
                        ><span
                            :class="
                                entry.side === 'chung'
                                    ? themeClasses.chung
                                    : themeClasses.hong
                            "
                            >{{ entry.name }}</span
                        ><span
                            v-if="index === 0 && bout.entries.length === 2"
                            class="mx-[15px] font-normal text-[#a5b29a]"
                        >
                            /
                        </span></span
                    >
                </h3>
            </div>
            <span :class="[badgeBase, badgeClass(bout.status)]">{{
                labels[bout.status]
            }}</span>
        </div>
        <div
            v-if="bout.winner_entry_id"
            class="mb-4 rounded-lg bg-[#e5f2e2] px-[18px] py-[13px] font-bold text-[#3a764b]"
        >
            Winner: {{ entryName(bout.winner_entry_id) }}
            <small class="text-[11px] font-normal">{{
                bout.resolution_reason
            }}</small>
        </div>
        <div
            v-else-if="bout.resolution_reason"
            class="mb-4 rounded-lg bg-[#e5f2e2] px-[18px] py-[13px] text-xs text-[#3a764b]"
        >
            <small>{{ bout.resolution_reason }}</small>
        </div>
        <div
            v-if="bout.performances.length"
            class="grid grid-cols-2 gap-[15px] max-[850px]:grid-cols-1"
        >
            <section
                v-for="p in orderedPerformances"
                :key="p.id"
                class="rounded-[10px] border p-5"
                :class="perfClass(p.status)"
            >
                <div class="mb-[14px] text-xs">
                    <b>{{ entryName(p.entry_id) }}</b
                    ><span :class="[badgeBase, badgeClass(p.status)]">{{
                        labels[p.status]
                    }}</span>
                </div>
                <p class="text-[13px]">
                    {{ p.form_name }}
                    <small
                        v-if="category.forms_per_round > 1"
                        class="mt-[5px] text-[10px] text-[#87967c]"
                        >Form {{ p.form_number }} of
                        {{ category.forms_per_round }}</small
                    >
                </p>
                <audio
                    v-if="canOperate && p.music_url"
                    :src="p.music_url"
                    controls
                    preload="none"
                    class="my-3 w-full"
                >Audio playback is unavailable.</audio>
                <div
                    class="my-[14px] text-[28px] font-bold tabular-nums text-[#376c4b]"
                >
                    {{ fmt(p.result) }}
                </div>
                <p
                    v-if="p.appeal_pending"
                    class="my-3 rounded-lg border border-[#d7bd7a] bg-[#fffcf1] px-3 py-2 text-xs text-[#927020]"
                >
                    An appeal is under review. Score changes require a supervisor decision.
                </p>
                <PerformanceTiming :performance="p" />
                <p
                    v-if="p.status === 'scoring'"
                    class="text-[13px]"
                    :class="themeClasses.subtle"
                >
                    {{ p.submitted_count }} of {{ category.judge_count }} judges
                    have submitted scores.
                </p>
                <div
                    v-if="canOperate && tournament.status !== 'completed'"
                    class="flex flex-wrap items-center gap-[10px]"
                >
                    <button
                        v-if="p.status === 'pending' && p.id === nextPerformanceId"
                        :class="[btnBase, btnPrimary, btnSmall]"
                        :disabled="
                            action.processing ||
                            !round.forms_ready ||
                            !round.previous_completed ||
                            restFor(p) > 0
                        "
                        @click="command(p, 'start')"
                    >
                        {{
                            category.execution_mode === 'simultaneous' &&
                            category.format === 'knockout'
                                ? 'Start both entries together'
                                : 'Start performance'
                        }}
                    </button>
                    <button
                        v-if="p.status === 'running'"
                        :class="[btnBase, btnPrimary, btnSmall]"
                        :disabled="action.processing"
                        @click="command(p, 'finish')"
                    >
                        Finish performance and collect scores
                    </button>
                    <button
                        v-if="p.status === 'scoring'"
                        :class="[btnBase, btnPrimary, btnSmall]"
                        :disabled="
                            action.processing ||
                            p.submitted_count !== category.judge_count
                        "
                        @click="command(p, 'approve')"
                    >
                        Confirm and publish
                    </button>
                </div>
                <details v-if="canOperate && p.scores.length">
                    <summary>Judge scores and history</summary>
                    <div
                        class="border-b border-[#e4eada] py-2 text-[11px]"
                        v-for="score in p.scores"
                        :key="score.seat"
                    >
                        <div class="flex justify-between gap-3">
                            <span>
                                Seat {{ score.seat }} · revision
                                {{ score.revision }}
                            </span>
                            <b class="[direction:ltr]">
                                {{ rawScore(score.values, score.breakdown?.method) }}
                            </b>
                        </div>
                        <p
                            v-if="score.breakdown?.method === 'deductions_and_components_v1'"
                            class="mt-1 text-[10px]"
                            :class="themeClasses.subtle"
                        >
                            Accuracy deductions:
                            {{
                                score.breakdown.accuracy_penalties_hundredths.length
                                    ? score.breakdown.accuracy_penalties_hundredths
                                          .map((value) => (value / 100).toFixed(2))
                                          .join("، ")
                                    : "No deductions"
                            }}
                            · Presentation components:
                            {{
                                score.breakdown.presentation_components_hundredths
                                    .map((value) => (value / 100).toFixed(2))
                                    .join(" + ")
                            }}
                        </p>
                        <p
                            v-else-if="score.breakdown?.method === 'components_and_deductions_v1'"
                            class="mt-1 text-[10px]"
                            :class="themeClasses.subtle"
                        >
                            Accuracy components:
                            {{
                                score.breakdown.accuracy_components_hundredths
                                    .map((value) => (value / 100).toFixed(2))
                                    .join(" + ")
                            }}
                            · Presentation deductions:
                            {{
                                score.breakdown.presentation_penalties_hundredths.length
                                    ? score.breakdown.presentation_penalties_hundredths
                                          .map((value) => (value / 100).toFixed(2))
                                          .join("، ")
                                    : "No deductions"
                            }}
                        </p>
                        <p
                            v-else
                            class="mt-1 text-[10px]"
                            :class="themeClasses.subtle"
                        >Direct score recorded</p>
                        <ScoreCorrectionForm
                            v-if="['scoring', 'approved'].includes(p.status) && round.score_correction_open && !p.appeal_pending"
                            :key="score.id"
                            :performance="p"
                            :score="score"
                            :rules="category.rules"
                            :endpoint="`${base}/performances/${p.id}/proxy-scores`"
                        />
                        <p
                            v-else-if="p.status === 'approved' && !round.score_correction_open"
                            class="mt-2 text-[10px]"
                            :class="themeClasses.subtle"
                        >The score correction window for this stage is closed.</p>
                        <details v-if="score.history?.length" class="mt-2">
                            <summary>Submission and correction history</summary>
                            <div
                                v-for="revision in score.history"
                                :key="revision.revision"
                                class="flex justify-between gap-3 border-b border-[#e4eada] py-2 text-[10px]"
                            >
                                <span>
                                    {{ revision.revision }} ·
                                    {{ revision.changed_by_name }} ·
                                    {{
                                        new Date(revision.created_at).toLocaleString(
                                            "en-US",
                                        )
                                    }}
                                    <small v-if="revision.reason">
                                        · {{ revision.reason }}
                                    </small>
                                </span>
                                <b>
                                    {{
                                        rawScore(
                                            revision.snapshot,
                                            revision.snapshot.breakdown?.method,
                                        )
                                    }}
                                </b>
                            </div>
                        </details>
                    </div>
                </details>
            </section>
        </div>
        <FormErrors :errors="action.errors" />
        <p v-if="bout.resolution_reason?.startsWith('تغییر برنامه:')" class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900">
            {{ bout.resolution_reason }} · بازی همچنان در صف اجرا است.
        </p>
        <details v-if="canCancel && bout.status === 'pending' && bout.performances.every(p => p.status === 'pending')" class="mt-5 border-t border-[#e2e8de] pt-3">
            <summary>تغییر برنامهٔ بازی</summary>
            <form class="mt-3 grid gap-3" @submit.prevent="rescheduleBout">
                <p class="text-xs text-amber-800">این بازی به انتهای صف همین رده در این زمین منتقل می‌شود و نتیجه‌ای برای آن ثبت نمی‌شود.</p>
                <label :for="'reschedule-reason-' + bout.id">دلیل تغییر برنامه</label>
                <textarea :id="'reschedule-reason-' + bout.id" v-model="reschedule.reason" required minlength="5" maxlength="900"></textarea>
                <FormErrors :errors="reschedule.errors" />
                <button type="submit" :class="[btnBase, btnSecondary, btnSize]" :disabled="reschedule.processing">انتقال به انتهای صف</button>
            </form>
        </details>
        <details v-if="(canOperate || canCancel) && bout.status === 'pending' && bout.performances.every(p => p.status === 'pending')" class="mt-5 border-t border-[#e2e8de] pt-3">
            <summary>ثبت امتیاز بدون اجرای بازی</summary>
            <form class="mt-3 grid gap-3" @submit.prevent="submitAdministrativeScore">
                <p class="text-xs text-amber-800">امتیاز نهایی هر طرف را ثبت کنید. در بازی دو نفره، برنده از امتیاز بالاتر تعیین می‌شود.</p>
                <div v-for="entry in bout.entries" :key="entry.id">
                    <label :for="'administrative-score-' + bout.id + '-' + entry.id">امتیاز {{ entry.name }}</label>
                    <input :id="'administrative-score-' + bout.id + '-' + entry.id" v-model="administrativeScore.scores[entry.id]" type="number" step="0.000001" min="0" :max="maximumAdministrativeScore" required />
                </div>
                <label :for="'administrative-reason-' + bout.id">دلیل ثبت امتیاز بدون اجرا</label>
                <textarea :id="'administrative-reason-' + bout.id" v-model="administrativeScore.reason" required minlength="5" maxlength="900"></textarea>
                <FormErrors :errors="administrativeScore.errors" />
                <button type="submit" :class="[btnBase, btnSecondary, btnSize]" :disabled="administrativeScore.processing">ثبت امتیاز و نتیجه</button>
            </form>
        </details>
        <details
            v-if="
                (canOperate || canCancel) &&
                ['pending', 'running'].includes(bout.status) &&
                bout.performances.some((p) => p.status !== 'approved')
            "
            class="mt-5 border-t border-[#e2e8de] pt-3"
        >
            <summary>{{ canCancel ? 'تعیین نتیجه بدون اجرای بازی' : 'Withdrawal or absence' }}</summary>
            <form @submit.prevent="submitWalkover">
                <template v-if="bout.entries.length === 2">
                    <label :for="'walkover-winner-' + bout.id" class="mt-[15px]"
                    >Winning athlete</label
                ><select
                    :id="'walkover-winner-' + bout.id"
                    v-model.number="walkover.winner_entry_id"
                    required
                >
                    <option value="" disabled>Select winner</option>
                    <option
                        v-for="entry in bout.entries"
                        :key="entry.id"
                        :value="entry.id"
                    >
                        {{ entry.name }}
                    </option>
                </select>
                <label :for="'walkover-reason-' + bout.id" class="mt-[15px]"
                    >Reason for the opponent withdrawal or absence</label
                ><textarea
                    :id="'walkover-reason-' + bout.id"
                    v-model="walkover.reason"
                    required
                    minlength="5"
                    maxlength="900"
                    ></textarea>
                </template>
                <template v-else>
                    <p class="mt-3 text-xs" :class="themeClasses.subtle">
                        Athlete: <b>{{ bout.entries[0]?.name }}</b>
                    </p>
                    <label
                        :for="'walkover-reason-' + bout.id"
                        class="mt-[15px]"
                        >Reason for athlete withdrawal or absence</label
                    >
                    <textarea
                        :id="'walkover-reason-' + bout.id"
                        v-model="walkover.reason"
                        required
                        minlength="5"
                        maxlength="900"
                    ></textarea>
                </template>
                <CheckboxField
                    :id="'walkover-confirm-' + bout.id"
                    v-model="walkover.confirmed"
                    required
                    :label="`I confirm that unapproved performances in ${bout.entries.length === 2 ? 'this match will be cancelled and the winner recorded.' : 'this entry will be cancelled and the stage will continue.'}`"
                />
                <FormErrors :errors="walkover.errors" /><button
                    :class="[btnBase, btnSecondary, btnSize]"
                    class="mt-[15px]"
                    :disabled="walkover.processing"
                >
                    {{
                        bout.entries.length === 2
                            ? 'Record decision and complete match'
                            : 'Record withdrawal and continue stage'
                    }}
                </button>
            </form>
        </details>
        <div
            v-if="Object.keys(bout.totals).length"
            class="mt-[18px] flex justify-around gap-[25px] rounded-lg bg-[#eef4e9] p-[18px] max-[850px]:flex-col max-[850px]:gap-[10px]"
        >
            <span
                v-for="(score, id) in bout.totals"
                :key="id"
                class="flex items-center gap-5 text-xs max-[850px]:justify-between"
                >{{ entryName(Number(id)) }}
                <b class="text-[23px]">{{ fmt(score) }}</b></span
            >
        </div>
        <form
            v-if="
                canOperate &&
                !category.score_based &&
                bout.status === 'running' &&
                Object.keys(bout.totals).length === 2 &&
                !bout.winner_entry_id
            "
            class="mt-5 rounded-[10px] bg-[#fff8e5] p-5"
            @submit.prevent="
                resolution.post(base + '/bouts/' + bout.id + '/resolve', {
                    preserveScroll: true,
                })
            "
        >
            <h3>Tie: chief judge decision required</h3>
            <p class="my-[10px] text-xs text-[#8a783f]">
                Choose the winner under the event rules. The reason remains in the
                competition audit trail.
            </p>
            <label :for="'winner-' + bout.id" class="mt-3">Winner</label
            ><select
                :id="'winner-' + bout.id"
                v-model.number="resolution.winner_entry_id"
                required
            >
                <option value="" disabled>Select athlete</option>
                <option
                    v-for="entry in bout.entries"
                    :key="entry.id"
                    :value="entry.id"
                >
                    {{ entry.name }}
                </option>
            </select>
            <label :for="'reason-' + bout.id" class="mt-3">Decision reason</label
            ><textarea
                :id="'reason-' + bout.id"
                v-model="resolution.reason"
                required
                minlength="5"
                maxlength="1000"
            ></textarea>
            <FormErrors :errors="resolution.errors" /><button
                :class="[btnBase, btnPrimary, btnSize]"
                class="mt-[15px]"
                :disabled="resolution.processing"
            >
                Record winner and reason
            </button>
        </form>
    </article>
</template>
