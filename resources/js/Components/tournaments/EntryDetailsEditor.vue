<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import FormErrors from '../../Shared/Components/FormErrors.vue';
import DropdownSelect from '../../Shared/Components/DropdownSelect.vue';
import PersianDateField from './PersianDateField.vue';

const props = defineProps({ entry: Object, category: Object, tournament: Object, base: String });
const editDialog = ref(null);
const musicDialog = ref(null);
const genderOptions = [{ value: 'male', label: 'آقایان' }, { value: 'female', label: 'بانوان' }];
const form = useForm({ members: [] });
const musicForm = useForm({ _method: 'put', music: null });
const saveMusic = () => musicForm.post(props.base + '/entries/' + props.entry.id + '/music', {
    preserveScroll: true,
    forceFormData: true,
    onSuccess: () => musicForm.reset('music'),
});
const openMusicDialog = () => musicDialog.value?.showModal();
const closeMusicDialog = () => musicDialog.value?.close();
const closeEditDialog = () => editDialog.value?.close();
const beginEdit = () => {
    form.clearErrors();
    form.members = props.entry.members.map(member => ({ id: member.id, first_name: member.first_name, last_name: member.last_name, birth_date: member.birth_date, gender: member.gender, club: member.club || '' }));
    editDialog.value?.showModal();
};
const save = () => form.put(props.base + '/entries/' + props.entry.id, { preserveScroll: true, onSuccess: closeEditDialog });
</script>
<template>
    <!-- Keep entry editing styled with Tailwind utilities. -->
    <div class="[&_h3]:mb-3 [&_h3]:font-semibold [&_h3]:text-[#315747] [&_label]:mb-1 [&_label]:block [&_label]:text-xs [&_label]:font-semibold [&_label]:text-[#42664f] [&_input]:w-full [&_input]:rounded-lg [&_input]:border [&_input]:border-[#cfd9cc] [&_input]:bg-white [&_input]:px-3 [&_input]:py-2.5 [&_select]:w-full [&_select]:rounded-lg [&_select]:border [&_select]:border-[#cfd9cc] [&_select]:bg-white [&_select]:px-3 [&_select]:py-2.5 [&_button]:cursor-pointer [&_button]:hover:brightness-95">
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" class="inline-flex min-h-[34px] items-center justify-center rounded-lg border border-transparent bg-[#e8eee7] px-3 py-1.5 text-[11px] font-semibold text-[#42664f] disabled:cursor-wait disabled:opacity-55" @click="beginEdit">ویرایش ورزشکار</button>
            <button v-if="category.discipline === 'freestyle'" type="button" class="inline-flex min-h-[34px] items-center justify-center gap-1.5 rounded-lg border border-[#cbdccf] bg-[#f3f8f2] px-3 py-1.5 text-[11px] font-semibold text-[#286957] hover:bg-[#e8f1e7]" :aria-label="entry.has_music ? 'مدیریت موسیقی؛ آهنگ ثبت شده' : 'افزودن موسیقی'" @click="openMusicDialog">
                <span aria-hidden="true">♫</span>{{ entry.has_music ? 'مدیریت موسیقی · ثبت‌شده' : 'افزودن موسیقی' }}
            </button>
        </div>
        <dialog ref="editDialog" class="entry-dialog" @click.self="closeEditDialog">
            <div class="music-dialog__panel">
                <div class="music-dialog__heading">
                    <div>
                        <h3>ویرایش ورزشکار</h3>
                        <p>{{ entry.name }}</p>
                    </div>
                    <button type="button" class="music-dialog__close" aria-label="بستن" @click="closeEditDialog">×</button>
                </div>
                <form @submit.prevent="save" class="grid gap-4 whitespace-normal">
                    <p v-if="category.registration_locked" class="m-0 rounded-lg bg-[#faf7eb] px-3 py-2 text-xs leading-6 text-[#8b988a]">بعد از قرعه فقط نام و باشگاه قابل اصلاح است.</p>
                    <div v-for="(member, index) in form.members" :key="member.id" class="grid grid-cols-1 gap-4 min-[761px]:grid-cols-2">
                        <h3 v-if="form.members.length > 1" class="col-span-full">عضو {{ index + 1 }}</h3>
                        <div><label :for="`edit-first-${member.id}`">نام</label><input :id="`edit-first-${member.id}`" v-model="member.first_name" required maxlength="100"></div>
                        <div><label :for="`edit-last-${member.id}`">نام خانوادگی</label><input :id="`edit-last-${member.id}`" v-model="member.last_name" required maxlength="100"></div>
                        <PersianDateField :id="`edit-birth-${member.id}`" v-model="member.birth_date" label="تاریخ تولد (شمسی)" required :max-iso="tournament.starts_on" :disabled="category.registration_locked" />
                        <DropdownSelect :id="`edit-gender-${member.id}`" v-model="member.gender" label="جنسیت" :options="genderOptions" :disabled="category.registration_locked" />
                        <div><label :for="`edit-club-${member.id}`">باشگاه</label><input :id="`edit-club-${member.id}`" v-model="member.club" maxlength="100"></div>
                    </div>
                    <FormErrors :errors="form.errors" />
                    <div class="flex flex-wrap items-center gap-2.5">
                        <button class="inline-flex min-h-[38px] items-center justify-center rounded-lg border border-transparent bg-[#286957] px-4 py-2 text-xs font-semibold text-white disabled:cursor-wait disabled:opacity-55" :disabled="form.processing">ذخیرهٔ ورزشکار</button>
                        <button type="button" class="inline-flex min-h-[38px] items-center justify-center rounded-lg border border-transparent bg-[#e8eee7] px-4 py-2 text-xs font-semibold text-[#42664f] disabled:cursor-wait disabled:opacity-55" :disabled="form.processing" @click="closeEditDialog">انصراف</button>
                    </div>
                </form>
            </div>
        </dialog>
        <dialog v-if="category.discipline === 'freestyle'" ref="musicDialog" class="music-dialog" @click.self="closeMusicDialog">
            <div class="music-dialog__panel">
                <div class="music-dialog__heading">
                    <div>
                        <h3>{{ entry.has_music ? 'مدیریت موسیقی اجرا' : 'افزودن موسیقی اجرا' }}</h3>
                        <p>{{ entry.has_music ? 'برای این ورزشکار آهنگ ثبت شده است.' : 'هنوز آهنگی برای این ورزشکار ثبت نشده است.' }}</p>
                    </div>
                    <button type="button" class="music-dialog__close" aria-label="بستن" @click="closeMusicDialog">×</button>
                </div>
                <form class="grid gap-3" @submit.prevent="saveMusic">
                    <label :for="`entry-music-${entry.id}`">{{ entry.has_music ? 'انتخاب آهنگ جایگزین' : 'انتخاب فایل موسیقی' }}</label>
                    <input :id="`entry-music-${entry.id}`" type="file" accept=".mp3,.wav,.m4a,audio/*" required @change="musicForm.music = $event.target.files[0] || null">
                    <small class="text-xs leading-5 text-[#748276]">MP3، WAV یا M4A؛ حداکثر ۲۰ مگابایت. تا پیش از شروع اجرا امکان تغییر آهنگ وجود دارد.</small>
                    <FormErrors :errors="musicForm.errors" />
                    <button type="submit" class="rounded-lg bg-[#286957] px-3 py-2.5 text-xs font-semibold text-white disabled:cursor-wait disabled:opacity-50" :disabled="musicForm.processing || !musicForm.music">ذخیرهٔ آهنگ</button>
                </form>
            </div>
        </dialog>
    </div>
</template>
<style scoped>
.music-dialog {
    position: fixed;
    inset: 0;
    margin: auto;
    width: min(26rem, calc(100vw - 2rem));
    max-width: none;
    max-height: min(90dvh, 34rem);
    padding: 0;
    overflow: auto;
    color: #263b30;
    border: 1px solid #d6e0d4;
    border-radius: 1rem;
    background: #fff;
    box-shadow: 0 24px 70px rgb(24 45 33 / 24%);
}

.entry-dialog {
    position: fixed;
    inset: 0;
    width: min(48rem, calc(100vw - 2rem));
    max-width: none;
    max-height: min(90dvh, 48rem);
    margin: auto;
    padding: 0;
    overflow: auto;
    color: #263b30;
    border: 1px solid #d6e0d4;
    border-radius: 1rem;
    background: #fff;
    box-shadow: 0 24px 70px rgb(24 45 33 / 24%);
}

.entry-dialog::backdrop,
.music-dialog::backdrop {
    background: rgb(20 32 25 / 42%);
    backdrop-filter: blur(2px);
}

.music-dialog__panel {
    display: grid;
    gap: 1.1rem;
    padding: clamp(1rem, 4vw, 1.4rem);
}

.music-dialog__heading {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1rem;
}

.music-dialog__heading h3 {
    margin: 0 0 .3rem;
    color: #315747;
}

.music-dialog__heading p {
    margin: 0;
    font-size: .8rem;
    color: #748276;
}

.music-dialog__close {
    display: inline-grid;
    width: 2rem;
    height: 2rem;
    flex: 0 0 auto;
    place-items: center;
    border: 0;
    border-radius: 999px;
    background: #edf2eb;
    color: #42664f;
    font-size: 1.35rem;
}
</style>
