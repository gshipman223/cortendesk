{{-- Modified by GIA Consulting: global helper for the chunked upload widget; included in full page HTML (not inside a Livewire morph). --}}
<script>
    function mgmtChunkUpload(purpose, model) {
        return {
            busy: false, done: false, error: false, pct: 0, status: '',
            async start() {
                const file = this.$refs.file.files[0];
                if (!file) return;
                const csrf = document.querySelector('meta[name="csrf-token"]').content;
                const hdr = { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' };
                this.busy = true; this.done = false; this.error = false; this.pct = 0; this.status = '';
                try {
                    let r = await fetch(@js(route('mgmt.uploads.start')), { method: 'POST', headers: { ...hdr, 'Content-Type': 'application/json' },
                        body: JSON.stringify({ purpose, filename: file.name, size: file.size }) });
                    let j = await r.json();
                    if (!r.ok) throw new Error(j.error || j.message || r.status);
                    const token = j.token, chunk = j.chunk;
                    let offset = 0;
                    while (offset < file.size) {
                        const part = file.slice(offset, offset + chunk);
                        let tries = 0;
                        for (;;) {
                            r = await fetch(@js(url('/mgmt/uploads')) + '/' + token + '?offset=' + offset, { method: 'POST', headers: { ...hdr, 'Content-Type': 'application/octet-stream' }, body: part });
                            j = await r.json().catch(() => ({}));
                            if (r.ok) break;
                            if (r.status === 409 && typeof j.received === 'number') { offset = j.received; break; }
                            if (++tries >= 3) throw new Error(j.error || r.status);
                        }
                        offset = r.ok ? j.received : offset;
                        this.pct = Math.round(offset / file.size * 100);
                        this.status = this.pct + '%';
                    }
                    this.done = true; this.status = @js(__('mgmt.upload_done')) + ' ' + file.name;
                    this.$wire.set(model, token);
                } catch (e) {
                    this.error = true; this.status = @js(__('mgmt.upload_failed')) + ' ' + e.message;
                } finally { this.busy = false; }
            },
        };
    }
</script>
