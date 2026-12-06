<?php

// Modified by GIA Consulting: GIA RD remote management, saved script library.

namespace App\Livewire\Mgmt;

use App\Models\ConsoleAudit;
use App\Models\MgmtScript;
use App\Services\Mgmt\Access;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Scripts extends Component
{
    public bool $showForm = false;

    #[Locked]
    public ?int $editing = null;

    public ?int $viewing = null;

    public string $name = '';

    public string $description = '';

    public string $interpreter = 'powershell';

    public string $content = '';

    public string $minLevel = 'admin';

    public bool $operatorSafe = false;

    public int $timeout = 300;

    public string $runAs = 'system';

    public function mount(): void
    {
        abort_unless(Access::allows(auth()->user(), 'scripts', 'viewer'), 403);
    }

    public function create(): void
    {
        abort_unless(Access::allows(auth()->user(), 'scripts', 'admin'), 403);
        $this->reset(['editing', 'name', 'description', 'content', 'operatorSafe']);
        $this->interpreter = 'powershell';
        $this->minLevel = 'admin';
        $this->timeout = 300;
        $this->runAs = 'system';
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        abort_unless(Access::allows(auth()->user(), 'scripts', 'admin'), 403);
        $s = MgmtScript::findOrFail($id);
        $this->editing = $s->id;
        $this->name = $s->name;
        $this->description = (string) $s->description;
        $this->interpreter = $s->interpreter;
        $this->content = $s->content;
        $this->minLevel = $s->min_level;
        $this->operatorSafe = $s->operator_safe;
        $this->timeout = $s->timeout;
        $this->runAs = $s->run_as;
        $this->showForm = true;
    }

    public function save(): void
    {
        abort_unless(Access::allows(auth()->user(), 'scripts', 'admin'), 403);
        $data = $this->validate([
            'name' => ['required', 'string', 'max:160', Rule::unique('mgmt_scripts', 'name')->ignore($this->editing)],
            'description' => ['nullable', 'string', 'max:1000'],
            'interpreter' => ['required', Rule::in(MgmtScript::INTERPRETERS)],
            'content' => ['required', 'string', 'max:1048576'],
            'minLevel' => ['required', Rule::in(['operator', 'admin'])],
            'operatorSafe' => ['boolean'],
            'timeout' => ['required', 'integer', 'min:1', 'max:3600'],
            'runAs' => ['required', Rule::in(['system', 'user'])],
        ]);
        $content = str_replace("\r\n", "\n", $data['content']);
        $script = MgmtScript::updateOrCreate(['id' => $this->editing], [
            'name' => $data['name'], 'description' => $data['description'] ?: null, 'interpreter' => $data['interpreter'],
            'content' => $content, 'sha256' => hash('sha256', $content), 'min_level' => $data['minLevel'],
            'operator_safe' => $data['operatorSafe'], 'timeout' => $data['timeout'], 'run_as' => $data['runAs'],
            'updated_by' => auth()->id(),
        ] + ($this->editing ? [] : ['created_by' => auth()->id()]));
        ConsoleAudit::record('mgmt.script.save', "script {$script->name} saved (sha256 {$script->sha256}, ".($script->operator_safe ? 'operator-safe' : 'admin only').')', 'mgmt_script', (string) $script->id);
        $this->showForm = false;
    }

    public function delete(int $id): void
    {
        abort_unless(Access::allows(auth()->user(), 'scripts', 'admin'), 403);
        $s = MgmtScript::findOrFail($id);
        ConsoleAudit::record('mgmt.script.delete', "script {$s->name} deleted", 'mgmt_script', (string) $s->id);
        $s->delete();
    }

    public function view(int $id): void
    {
        $this->viewing = $this->viewing === $id ? null : $id;
    }

    public function render()
    {
        return view('livewire.mgmt.scripts', [
            'scripts' => MgmtScript::orderBy('name')->get(),
            'isAdmin' => Access::allows(auth()->user(), 'scripts', 'admin'),
        ]);
    }
}
