{{-- WhatsApp-Erinnerung: gleich fuer Anlegen, Bearbeiten und „Mehrere Termine“. --}}
@if($this->availableWhatsAppTemplates->isNotEmpty())
    <div class="border-t border-[var(--ui-border)]/60 pt-4">
        <label class="block text-sm font-bold text-[var(--ui-secondary)] mb-2">WhatsApp-Erinnerung</label>
        <div class="grid grid-cols-2 gap-4">
            <x-ui-input-select
                name="reminder_wa_template_id"
                label="WA-Template"
                :options="$this->availableWhatsAppTemplates"
                optionValue="id"
                optionLabel="name"
                :nullable="true"
                nullLabel="— Keine Erinnerung —"
                wire:model.live="reminder_wa_template_id"
            />
            <x-ui-input-text name="reminder_hours_before" label="Stunden vorher" wire:model="reminder_hours_before" type="number" min="1" placeholder="z.B. 24" />
        </div>
        @if($this->selectedTemplateInfo && ($this->selectedTemplateInfo['body_var_count'] > 0 || $this->selectedTemplateInfo['has_url_button']))
            <div class="mt-3 p-3 bg-blue-50 border border-blue-200 rounded-lg">
                <label class="block text-xs font-bold text-blue-800 mb-2">Template-Variablen zuordnen</label>
                <div class="space-y-2">
                    @for($i = 1; $i <= $this->selectedTemplateInfo['body_var_count']; $i++)
                        @php
                            $paramLabel = $this->selectedTemplateInfo['param_labels'][$i] ?? $i;
                            $paramDisplay = '{{ ' . $paramLabel . ' }}';
                        @endphp
                        <div class="flex items-center gap-2">
                            <span class="text-xs text-blue-700 w-28 shrink-0">
                                {{ $paramDisplay }}
                            </span>
                            <select wire:model="reminder_wa_template_variables.body_{{ $i }}" class="flex-1 text-xs border border-blue-300 rounded px-2 py-1">
                                <option value="">— Nicht zugeordnet —</option>
                                @foreach(\Platform\Recruiting\Models\RecInterview::TEMPLATE_VARIABLE_SOURCES as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endfor
                    @if($this->selectedTemplateInfo['has_url_button'])
                        <div class="flex items-center gap-2">
                            <span class="text-xs text-blue-700 w-28 shrink-0">URL-Button</span>
                            <select wire:model="reminder_wa_template_variables.url_button" class="flex-1 text-xs border border-blue-300 rounded px-2 py-1">
                                <option value="">— Nicht zugeordnet —</option>
                                @foreach(\Platform\Recruiting\Models\RecInterview::TEMPLATE_VARIABLE_SOURCES as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
@endif
