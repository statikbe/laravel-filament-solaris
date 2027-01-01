@props(['wireModel'])

<div
    x-data="{
        files: [],
        add(picker) {
            this.sync([...this.files, ...picker.files]);
            picker.value = '';
        },
        remove(index) {
            this.sync(this.files.filter((_, i) => i !== index));
        },
        {{-- Through an input of its own: a change event on the picker would pick its files again, without end. --}}
        sync(files) {
            const transfer = new DataTransfer();
            files.forEach((file) => transfer.items.add(file));
            this.files = files;
            this.$refs.upload.files = transfer.files;
            this.$refs.upload.dispatchEvent(new Event('change', { bubbles: true }));
        },
    }"
    @solaris-clear-refinement-attachments.window="sync([])"
    class="flex items-center gap-2 flex-wrap"
>
    <input x-ref="picker" @change="add($event.target)" type="file" multiple class="hidden" />
    <input x-ref="upload" wire:model="{{ $wireModel }}" type="file" multiple class="hidden" aria-hidden="true" tabindex="-1" />

    <button
        type="button"
        @click="$refs.picker.click()"
        class="inline-flex items-center justify-center rounded-md border border-gray-300 bg-white p-1.5 text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
        :title="@js(filament_solaris_trans('conversation.attach_files'))"
    >
        <x-filament::icon
            :icon="\Statikbe\FilamentSolaris\Enums\SolarisIcon::ConversationAttachment->resolve()"
            class="h-4 w-4"
        />
    </button>

    <template x-for="(file, index) in files" :key="index">
        <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-1 text-xs text-gray-700 dark:bg-white/10 dark:text-gray-300">
            <span x-text="file.name"></span>
            <button type="button" @click="remove(index)" class="hover:text-red-500" aria-label="Remove">
                &times;
            </button>
        </span>
    </template>
</div>
