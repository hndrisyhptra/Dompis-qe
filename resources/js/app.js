import "./bootstrap";
import { signaturePad, baBongkarForm } from './ba-bongkar';
window.signaturePad = signaturePad;
window.baBongkarForm = baBongkarForm;
import { installAuthSessionGuard } from "./auth-session";
import { copyableValue } from "./copyable-value";
import { technicianLocation } from "./technician-location";

window.copyableValue = copyableValue;
window.technicianLocation = technicianLocation;

installAuthSessionGuard();

import Alpine from "alpinejs";

let imageCompressionPromise;
const loadImageCompression = () => imageCompressionPromise ??= import("browser-image-compression").then((module) => module.default);

const COMPRESS_OPTS = {
    maxWidthOrHeight: 1920,
    maxSizeMB: 1,
    initialQuality: 0.72,
    useWebWorker: true,
};
const THUMB_OPTS = {
    maxWidthOrHeight: 360,
    maxSizeMB: 0.06,
    initialQuality: 0.6,
    fileType: "image/webp",
    useWebWorker: true,
};
const MAX_BROWSER_UPLOAD_BYTES = Math.floor(1.75 * 1024 * 1024);
const MAX_CONCURRENT_EVIDENCE_UPLOADS = 2;

const isImageFile = (file) => file.type.startsWith("image/");

/**
 * Kompres gambar tanpa mengubah nama, MIME type, atau ekstensi file aslinya.
 * Non-gambar (PDF) dikembalikan apa adanya.
 * Bila kompresi gagal (browser tua / gambar rusak), pakai file asli.
 */
async function compressImage(file, opts) {
    if (!isImageFile(file)) return file;
    try {
        const imageCompression = await loadImageCompression();
        const blob = await imageCompression(file, {
            ...opts,
            fileType: file.type,
        });
        return new File([blob], file.name, {
            type: file.type,
            lastModified: file.lastModified || Date.now(),
        });
    } catch (_) {
        try {
            const imageCompression = await loadImageCompression();
            // Sejumlah browser mobile tidak dapat memakai Web Worker. Ulangi di main thread.
            const blob = await imageCompression(file, {
                ...opts,
                useWebWorker: false,
                fileType: file.type,
            });
            return new File([blob], file.name, {
                type: file.type,
                lastModified: file.lastModified || Date.now(),
            });
        } catch (_) {
            return file;
        }
    }
}

async function makeThumb(file) {
    if (!isImageFile(file)) return null;
    try {
        const imageCompression = await loadImageCompression();
        const blob = await imageCompression(file, THUMB_OPTS);
        return new File([blob], "thumb.webp", { type: "image/webp" });
    } catch (e) {
        return null;
    }
}

window.evidenceUploader = (options = {}) => ({
    expanded: options.expanded ?? true,
    endpoint: options.endpoint ?? null, // set => mode antrean async per-file
    maxFiles: options.maxFiles ?? 12,
    optional: options.optional ?? false,
    optionalSkipped: options.optionalSkipped ?? false,
    choiceEndpoint: options.choiceEndpoint ?? null,
    optionalSaving: false,
    optionalError: "",
    selectionError: "",
    meta: {
        category: options.category ?? null,
        type: options.type ?? "PHOTO",
        designator_id: options.designatorId ?? null,
        note: options.note ?? null,
        latitude: options.latitude ?? null,
        longitude: options.longitude ?? null,
    },
    files: [], // mode form (replace / no-JS fallback)
    queue: [], // mode antrean
    running: 0,
    preview: null,

    get queueActive() {
        return this.queue.length > 0;
    },
    get queueBusy() {
        return this.queue.some(
            (q) =>
                q.status === "compressing" ||
                q.status === "uploading" ||
                q.status === "queued",
        );
    },
    get queueFailed() {
        return this.queue.some((q) => q.status === "error");
    },
    get queueSelectedCount() {
        return this.queue.filter((q) => q.status === "selected").length;
    },
    get formReady() {
        return (
            this.files.length > 0 &&
            this.files.every((item) => !item.compressing && !item.error)
        );
    },

    // ---- mode antrean (endpoint) --------------------------------------

    async skipOptional() {
        return this.saveOptional(true);
    },

    async saveOptional(unavailable) {
        if (!this.optional || !this.choiceEndpoint || this.queueActive || this.files.length || this.optionalSaving) return false;
        if (this.optionalSkipped === unavailable) return true;
        this.optionalSaving = true;
        this.optionalError = "";
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(this.choiceEndpoint, {
                method: "PUT", credentials: "same-origin", signal: controller.signal,
                headers: {
                    "Accept": "application/json", "Content-Type": "application/json",
                    "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.content ?? "",
                },
                body: JSON.stringify({ category: this.meta.category, unavailable }),
            });
            const result = await response.json();
            if (!response.ok || result.unavailable !== unavailable) {
                throw new Error(response.status === 419 ? "Sesi kedaluwarsa. Muat ulang halaman sebelum menyimpan." : (Object.values(result.errors ?? {}).flat()[0] || result.message || "Pilihan belum berhasil disimpan."));
            }
            this.optionalSkipped = unavailable;
            this.selectionError = "";
            return true;
        } catch (error) {
            this.optionalError = error.name === "AbortError" ? "Penyimpanan melewati batas waktu. Coba lagi." : (error.message || "Koneksi bermasalah. Pilihan belum tersimpan.");
            return false;
        } finally {
            clearTimeout(timeout);
            this.optionalSaving = false;
        }
    },

    async selectQueue(event) {
        if (!event.target.files.length) return;
        if (this.optionalSkipped && !(await this.saveOptional(false))) return;
        this.selectionError = "";
        const available = Math.max(0, this.maxFiles - this.queue.length);
        const allPicked = Array.from(event.target.files);
        const picked = allPicked.slice(0, available);
        if (allPicked.length > available) {
            this.selectionError = `Maksimal ${this.maxFiles} file dalam satu kali upload.`;
        }
        event.target.value = "";
        for (const file of picked) {
            const item = {
                id: `${Date.now()}-${Math.random().toString(36).slice(2)}`,
                name: file.name,
                origSize: file.size,
                size: file.size,
                isImage: isImageFile(file),
                previewUrl: URL.createObjectURL(file),
                status: "selected",
                progress: 0,
                error: "",
                raw: file,
            };
            this.queue.push(item);
        }
    },

    startUploads() {
        this.queue.forEach((item) => {
            if (item.status === "selected") item.status = "queued";
        });
        this.pump();
    },

    pump() {
        while (this.running < MAX_CONCURRENT_EVIDENCE_UPLOADS) {
            const next = this.queue.find((q) => q.status === "queued");
            if (!next) break;
            this.running++;
            this.uploadItem(next).finally(() => {
                this.running--;
                this.pump();
                this.maybeFinish();
            });
        }
    },

    async uploadItem(item) {
        try {
            item.status = "compressing";
            const file = await compressImage(item.raw, COMPRESS_OPTS);
            if (isImageFile(file) && file.size > MAX_BROWSER_UPLOAD_BYTES) {
                throw new Error(
                    "File masih lebih dari 1,75 MB setelah kompresi. Pilih foto yang lebih kecil.",
                );
            }
            const thumb = await makeThumb(file);
            item.size = file.size;

            item.status = "uploading";
            item.progress = 0;
            const evidence = await this.xhrUpload(file, thumb, (pct) => {
                item.progress = pct;
            });
            item.status = "done";
            item.progress = 100;
            item.evidence = evidence;
        } catch (e) {
            item.status = "error";
            item.error = e?.message || "Upload gagal";
        }
    },

    retry(item) {
        item.status = "queued";
        item.error = "";
        item.progress = 0;
        this.pump();
    },

    removeQueued(item) {
        if (!["selected", "queued", "error"].includes(item.status)) return;
        if (item.previewUrl) URL.revokeObjectURL(item.previewUrl);
        this.queue = this.queue.filter((q) => q !== item);
        this.maybeFinish();
    },

    maybeFinish() {
        if (this.queue.length && this.queue.every((q) => q.status === "done")) {
            // Semua sukses -> muat ulang supaya galeri server ter-render dengan evidence baru.
            window.location.reload();
        }
    },

    xhrUpload(file, thumb, onProgress) {
        return new Promise((resolve, reject) => {
            const form = new FormData();
            form.append("file", file, file.name);
            if (thumb) form.append("thumb", thumb, "thumb.webp");
            form.append("category", this.meta.category ?? "");
            form.append("type", this.meta.type ?? "PHOTO");
            if (this.meta.designator_id)
                form.append("designator_id", this.meta.designator_id);
            if (this.meta.note) form.append("note", this.meta.note);
            if (this.meta.latitude != null)
                form.append("latitude", this.meta.latitude);
            if (this.meta.longitude != null)
                form.append("longitude", this.meta.longitude);

            const xhr = new XMLHttpRequest();
            // Selalu upload ke origin yang sedang dibuka. URL absolut dari
            // APP_URL/proxy yang salah skema (http vs https) akan diblokir
            // browser mobile sebagai network error sebelum mencapai Laravel.
            const uploadUrl = new URL(this.endpoint, window.location.origin);
            xhr.open("POST", uploadUrl.pathname + uploadUrl.search);
            xhr.timeout = 120000;
            xhr.setRequestHeader("X-CSRF-TOKEN", window.CSRF_TOKEN || "");
            xhr.setRequestHeader("Accept", "application/json");
            xhr.upload.onprogress = (e) => {
                if (e.lengthComputable)
                    onProgress(Math.round((e.loaded / e.total) * 100));
            };
            xhr.onload = () => {
                if (xhr.status >= 200 && xhr.status < 300) {
                    try {
                        resolve(JSON.parse(xhr.responseText));
                    } catch (_) {
                        resolve({});
                    }
                } else if (xhr.status === 422) {
                    let msg = "File ditolak server";
                    try {
                        const j = JSON.parse(xhr.responseText);
                        msg =
                            j.message ||
                            Object.values(j.errors || {})[0]?.[0] ||
                            msg;
                    } catch (_) {}
                    reject(new Error(msg));
                } else if (xhr.status === 413) {
                    reject(
                        new Error("Ukuran foto melebihi batas upload server."),
                    );
                } else if (xhr.status === 419) {
                    reject(
                        new Error(
                            "Sesi berakhir. Muat ulang halaman lalu coba kembali.",
                        ),
                    );
                } else {
                    reject(
                        new Error(
                            `Upload gagal (${xhr.status}). Silakan coba kembali.`,
                        ),
                    );
                }
            };
            xhr.onerror = () =>
                reject(
                    new Error(
                        navigator.onLine
                            ? "Koneksi upload diputus server. Coba ulangi; jika tetap gagal, periksa batas upload Nginx/PHP."
                            : "Perangkat sedang offline. Periksa koneksi lalu coba lagi.",
                    ),
                );
            xhr.onabort = () =>
                reject(new Error("Upload dibatalkan sebelum selesai."));
            xhr.ontimeout = () =>
                reject(new Error("Upload melewati batas waktu 2 menit."));
            xhr.send(form);
        });
    },

    // ---- mode form (replace / fallback) -----------------------------

    async selectFiles(event) {
        this.releasePreviews();
        this.selectionError = "";
        const allPicked = Array.from(event.target.files);
        const picked = allPicked.slice(0, this.maxFiles);
        if (allPicked.length > this.maxFiles) {
            this.selectionError = `Maksimal ${this.maxFiles} file dalam satu kali upload.`;
        }
        this.files = picked.map((file) => ({
            file,
            name: file.name,
            size: file.size,
            type: file.type,
            isImage: isImageFile(file),
            url: URL.createObjectURL(file),
            compressing: isImageFile(file),
            error: "",
        }));
        // Kompres di belakang layar lalu sinkronkan ke <input> untuk submit native.
        await Promise.all(
            this.files.map(async (item) => {
                if (!item.isImage) return;
                item.file = await compressImage(item.file, COMPRESS_OPTS);
                item.size = item.file.size;
                item.compressing = false;
                if (item.isImage && item.file.size > MAX_BROWSER_UPLOAD_BYTES) {
                    item.error =
                        "File masih lebih dari 1,75 MB setelah kompresi.";
                }
            }),
        );
        if (this.formReady) this.syncInput();
    },

    removeFile(index) {
        const removed = this.files[index];
        if (removed?.url) URL.revokeObjectURL(removed.url);
        if (this.preview === removed) this.preview = null;
        this.files.splice(index, 1);
        if (!this.files.length) {
            this.$refs.input.value = "";
        } else {
            this.syncInput();
        }
    },

    syncInput() {
        try {
            const transfer = new DataTransfer();
            this.files.forEach((item) => transfer.items.add(item.file));
            this.$refs.input.files = transfer.files;
            return true;
        } catch (_) {
            // Safari lama mempertahankan file asli pada input; jangan kosongkan pilihan pengguna.
            return false;
        }
    },

    // ---- preview modal (dipakai kedua mode) ------------------------

    openPreview(item) {
        this.preview = {
            url: item.url ?? item.previewUrl,
            name: item.name,
            size: item.size,
            isImage: item.isImage,
        };
        document.body.classList.add("overflow-hidden");
    },

    openStoredPreview(url, name, mime, size) {
        this.preview = {
            url,
            name,
            size: Number(size || 0),
            type: mime || "",
            isImage: (mime || "").startsWith("image/"),
            persisted: true,
        };
        document.body.classList.add("overflow-hidden");
    },

    closePreview() {
        this.preview = null;
        document.body.classList.remove("overflow-hidden");
    },

    releasePreviews() {
        this.files.forEach((item) => {
            if (item.url) URL.revokeObjectURL(item.url);
        });
    },

    formatSize(bytes) {
        if (!bytes) return "—";
        if (bytes < 1024 * 1024)
            return `${Math.max(1, Math.round(bytes / 1024))} KB`;
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    },
});

const emptyDatek = () => ({
    kategori: "",
    odc: [],
    odp: [],
    gpon: [],
    kabel: [],
    ip: [],
    olt: false,
    rca: "",
    est: "",
    pic: { nama: "", telp: "" },
});

const normalizeDatek = (raw) => {
    const d = {
        ...emptyDatek(),
        ...(raw && typeof raw === "object" ? raw : {}),
    };
    const list = (v) => (Array.isArray(v) ? v.map(String) : []);
    d.odc = list(d.odc);
    d.odp = list(d.odp);
    d.kabel = list(d.kabel);
    d.ip = list(d.ip);
    d.gpon = Array.isArray(d.gpon)
        ? d.gpon.map((g) => ({
              name: String(g?.name ?? ""),
              ip: g?.ip ? String(g.ip) : "",
              ports: Array.isArray(g?.ports) ? g.ports.map(String) : [],
          }))
        : [];
    d.olt = Boolean(d.olt);
    d.kategori = d.kategori == null ? "" : String(d.kategori);
    d.rca = d.rca == null ? "" : String(d.rca);
    d.est = d.est == null ? "" : String(d.est);
    d.pic = {
        nama: String(d.pic?.nama ?? ""),
        telp: String(d.pic?.telp ?? ""),
    };
    return d;
};

window.lopForm = (options = {}) => ({
    validateIncident: options.validateIncident ?? false,
    ihldIdEndpoint: options.ihldIdEndpoint ?? "",
    ignoreIhldLopId: options.ignoreIhldLopId ?? null,
    ihldCheckRequestId: 0,
    ihldCheckTimer: null,
    ihldCheck: {
        loading: false,
        error: false,
        available: null,
        message: "",
        lastValue: "",
    },
    incidentTicketTypes: options.incidentTicketTypes ?? {},
    lookupRequestId: 0,
    form: {
        incident: "",
        sto: "",
        branch: "",
        area: "3",
        segment: "",
        segments: [],
        program_type: "",
        budget_type: "",
        job_description: "",
        ticket_summary: "",
        ihld_id: "",
        nama_lop: "",
        ...(options.initial ?? {}),
        datek: normalizeDatek(options.initial?.datek),
    },
    datekText: { odc: "", odp: "", gpon: "", kabel: "" },
    datekParsing: false,
    template:
        options.template ?? "{area}{sto}_{program_code}_{incident}_{segment}",
    programCodes: options.programCodes ?? {},
    segmentLabels: options.segmentLabels ?? {},
    maxSegments: options.maxSegments ?? 5,
    segmentOpen: false,
    segmentQuery: "",
    segmentDropdownPos: { top: 0, left: 0, width: 0 },
    areas: options.areas ?? [],
    branches: options.branches ?? [],
    serviceAreas: options.serviceAreas ?? [],
    perangkatOpen: true,
    jalurOpen: true,
    nameManuallyEdited: false,

    get filteredBranches() {
        if (!this.form.area) return [];
        return this.branches.filter(
            (b) => String(b.area_code || "") === String(this.form.area),
        );
    },

    get filteredServiceAreas() {
        if (!this.form.branch) return [];
        return this.serviceAreas.filter(
            (sa) => String(sa.branch || "") === String(this.form.branch),
        );
    },

    get incidentQueryKey() {
        return `${String(this.form.incident ?? "").trim().toUpperCase()}|${this.form.program_type}`;
    },

    get incidentNeedsCheck() {
        const incident = String(this.form.incident ?? "").trim().toUpperCase();
        return this.validateIncident && incident !== "" && !incident.startsWith("INP") &&
            this.incidentTicketTypes[this.form.program_type] !== null;
    },

    get incidentValid() {
        if (!this.validateIncident) return true;
        if (!this.form.program_type) return false;
        if (!this.incidentNeedsCheck) return true;
        return this.lookup.found === true && !this.lookup.error &&
            this.lookup.validation?.valid === true && this.lookup.validationFor === this.incidentQueryKey;
    },

    get canSubmitLop() {
        return !this.validateIncident || (!this.lookup.loading && !this.manualGen.loading &&
            !this.lookup.duplicate && this.incidentValid);
    },

    lookup: {
        loading: false,
        error: false,
        notFound: false,
        message: "",
        warnings: [],
        lastQuery: null,
        mode: null,
        summaryTitle: "",
        summaryText: "",
        duplicate: null,
        validation: null,
        validationFor: null,
        found: false,
    },
    manualGen: { loading: false, message: "" },

    init() {
        // Normalisasi initial: support segment string lama atau array segments
        const init = options.initial ?? {};
        // Jika initial.segments adalah array string, pakai itu untuk multi
        if (Array.isArray(init.segments) && init.segments.length) {
            this.form.segments = init.segments
                .map((v) => String(v).toLowerCase().trim())
                .filter(Boolean);
        } else if (Array.isArray(init.segment) && init.segment.length) {
            this.form.segments = init.segment
                .map((v) => String(v).toLowerCase().trim())
                .filter(Boolean);
        } else if (typeof init.segment === "string" && init.segment) {
            this.form.segments = [init.segment.toLowerCase().trim()];
            this.form.segment = init.segment.toLowerCase().trim();
        } else if (typeof init.segments === "string" && init.segments) {
            this.form.segments = [init.segments.toLowerCase().trim()];
        }

        // Pertahankan kompatibilitas data segmen lama.
        if (this.form.segments.length && !this.form.segment) {
            this.form.segment = this.form.segments[0];
        }

        this.syncProgramRules(false);
        [
            "incident",
            "sto",
            "branch",
            "area",
            "segment",
            "segments",
            "program_type",
            "budget_type",
            "job_description",
        ].forEach((field) =>
            this.$watch(`form.${field}`, () => this.regenerateName()),
        );
        // watcher khusus segments array deep
        this.$watch("form.segments", () => this.regenerateName(), {
            deep: true,
        });
        this.$watch("form.area", () => this.onAreaChange());
        this.$watch("form.branch", () => this.onBranchChange());
        this.$watch("form.ihld_id", () => this.scheduleIhldCheck());
        this.$watch("form.program_type", () => {
            this.syncProgramRules();
            if (this.validateIncident) {
                this.resetIncidentLookup();
                this.lookupTicket();
            }
        });
        if (this.validateIncident) {
            this.$watch("form.incident", () => {
                this.resetIncidentLookup();
                if (String(this.form.incident).trim().toUpperCase().startsWith("INP")) this.markManualIncident();
            });
        }
        this.$watch("segmentOpen", (v) => {
            if (v) this.$nextTick(() => this.updateSegmentPos());
        });
        // update posisi dropdown saat resize/scroll (untuk teleport fixed)
        window.addEventListener("resize", () => {
            if (this.segmentOpen) this.updateSegmentPos();
        });
        window.addEventListener(
            "scroll",
            () => {
                if (this.segmentOpen) this.updateSegmentPos();
            },
            true,
        );
        if (!this.form.nama_lop) this.regenerateName(true);
        this.hydrateDatekText();
        if (this.form.ihld_id) this.scheduleIhldCheck();
        if (this.validateIncident && this.form.incident) this.lookupTicket();
    },

    updateSegmentPos() {
        const el = this.$refs.segmentBtn || this.$refs.segmentTrigger;
        if (!el) return;
        const r = el.getBoundingClientRect();
        // clamp lebar minimal 280
        const width = Math.max(r.width, 280);
        // jika dekat bottom viewport, dropdown akan tetap di bawah trigger (fixed), max-h-56 sudah scroll
        this.segmentDropdownPos = {
            top: r.bottom + 8,
            left: r.left,
            width: width,
        };
        // koreksi agar tidak keluar kanan viewport
        const vw = window.innerWidth;
        if (
            this.segmentDropdownPos.left + this.segmentDropdownPos.width >
            vw - 12
        ) {
            this.segmentDropdownPos.left = Math.max(
                12,
                vw - this.segmentDropdownPos.width - 12,
            );
        }
    },

    supportsMultipleSegments() {
        return true;
    },

    syncProgramRules(regenerate = true) {
        this.form.budget_type = this.form.program_type ? (['relok_utilitas', 'kuratif'].includes(this.form.program_type) ? 'CAPEX' : 'OPEX') : '';
        if (this.supportsMultipleSegments() && this.form.segments.length === 0) {
            this.form.segments = [this.form.segment || (this.form.program_type === 'relok_tiang' ? 'tiang' : '')].filter(Boolean);
        }
        if (!this.supportsMultipleSegments() && this.form.segments.length) {
            this.form.segment = this.form.segments[0];
        }
        this.segmentOpen = false;
        if (regenerate) this.regenerateName();
    },

    regenerateName(force = false) {
        if (this.nameManuallyEdited && !force) return;

        // Semua segmen terpilih ikut menjadi token nama LOP.
        let segmentToken = "";
        if (this.supportsMultipleSegments()) {
            const segs = Array.isArray(this.form.segments)
                ? this.form.segments
                : [];
            const tokens = [];
            const seen = new Set();
            for (const seg of segs) {
                const t = this.token(seg, true);
                if (!t || seen.has(t)) continue;
                seen.add(t);
                tokens.push(t);
            }
            segmentToken = tokens.join("_");
        } else {
            segmentToken = this.token(this.form.segment, true);
        }

        const values = {
            "{area}": this.token(this.form.area, true),
            "{sto}": this.token(this.form.sto, true),
            "{branch}": this.token(this.form.branch, true),
            "{segment}": segmentToken,
            "{segments}": segmentToken,
            "{program}": this.token(
                this.programLabel(this.form.program_type),
                true,
            ),
            "{program_code}": this.programCodes[this.form.program_type] ?? "",
            "{budget_type}": this.token(this.form.budget_type, true),
            "{incident}": this.token(this.form.incident, true),
            "{description}": this.token(this.form.job_description),
        };

        this.form.nama_lop = Object.entries(values)
            .reduce(
                (name, [placeholder, value]) =>
                    name.split(placeholder).join(value),
                this.template,
            )
            .replace(/_+/g, "_")
            .replace(/^_+|_+$/g, "");
    },

    resetGeneratedName() {
        this.nameManuallyEdited = false;
        this.regenerateName(true);
    },

    async lookupTicket() {
        const incident = String(this.form.incident ?? "").trim().toUpperCase();
        const program = this.form.program_type;
        const queryKey = this.incidentQueryKey;
        if (!incident || queryKey === this.lookup.lastQuery) return;
        if (incident.startsWith("INP")) {
            this.markManualIncident();
            return;
        }
        const requestId = ++this.lookupRequestId;
        const currentRequest = () => requestId === this.lookupRequestId &&
            incident === String(this.form.incident ?? "").trim().toUpperCase() && program === this.form.program_type;

        this.lookup.loading = true;
        this.lookup.error = false;
        this.lookup.notFound = false;
        this.lookup.message = "";
        this.lookup.warnings = [];
        this.lookup.duplicate = null;
        this.lookup.validation = null;
        this.lookup.validationFor = null;
        this.lookup.found = false;
        this.resetLookupSummary();
        this.manualGen.message = "";

        try {
            const params = new URLSearchParams({ incident });
            if (program) params.set("program_type", program);
            const res = await fetch(
                `/lop/ticket-lookup?${params.toString()}`,
                {
                    headers: { Accept: "application/json" },
                },
            );
            if (!currentRequest()) return;

            if (!res.ok) {
                this.lookup.error = true;
                this.lookup.message =
                    "Gagal mengambil data tiket. Isi field secara manual.";
                return;
            }

            const json = await res.json();
            if (!currentRequest()) return;
            this.lookup.duplicate = json.existing_lop || null;
            this.lookup.validation = json.incident_validation ?? null;
            this.lookup.validationFor = queryKey;
            this.lookup.found = json.found === true;
            this.lookup.error = Boolean(json.error);
            if (!json.error && (!this.validateIncident || this.incidentValid)) this.lookup.lastQuery = queryKey;

            if (!json.found) {
                this.lookup.error = Boolean(json.error) || this.lookup.validation?.valid === false;
                this.lookup.notFound = !json.error;
                this.lookup.message =
                    this.lookup.validation?.message || json.message ||
                    "Tiket tidak ditemukan di database. Buat nomor tiket manual di bawah.";
                return;
            }

            if (json.branch) {
                this.form.branch = json.branch;
                const b = this.branches.find((x) => x.name === json.branch);
                if (b && b.area_code) this.form.area = b.area_code;
            }
            if (json.sto) {
                if (!json.branch) {
                    const sa = this.serviceAreas.find(
                        (x) => x.workzone === json.sto,
                    );
                    if (sa) {
                        this.form.branch = sa.branch;
                        const b2 = this.branches.find(
                            (x) => x.name === sa.branch,
                        );
                        if (b2 && b2.area_code) this.form.area = b2.area_code;
                    }
                }
                this.form.sto = json.sto;
            }
            if (json.segment) {
                if (this.supportsMultipleSegments()) {
                    // Jika sudah ada, tambahkan tanpa duplikat (preserve order)
                    const seg = String(json.segment).toLowerCase().trim();
                    if (
                        seg &&
                        !this.form.segments.includes(seg) &&
                        this.form.segments.length < this.maxSegments
                    ) {
                        this.form.segments.push(seg);
                    }
                    // Sync single juga untuk kompatibilitas
                    if (!this.form.segment) this.form.segment = seg;
                } else {
                    this.form.segment = json.segment;
                }
            }
            this.form.ticket_summary = json.summary || "";
            this.applyDatek(json.datek);

            this.lookup.warnings = Array.isArray(json.warnings)
                ? json.warnings
                : [];
            if (this.lookup.validation?.valid === false) {
                this.lookup.error = true;
                this.lookup.message = this.lookup.validation.message;
                return;
            }
            this.lookup.message = this.lookup.validation?.message || "";
            if (this.validateIncident && !this.incidentValid) {
                this.lookup.mode = "pending";
                this.lookup.summaryTitle = "Tiket ditemukan, validasi belum selesai";
                this.lookup.summaryText = this.form.program_type
                    ? "Klik Cari Tiket untuk memvalidasi incident sesuai program terpilih."
                    : "Pilih Program untuk memeriksa kesesuaian jenis tiket.";
                return;
            }
            this.lookup.mode = "found";
            this.lookup.summaryTitle = "Tiket ditemukan di database";
            this.lookup.summaryText =
                "STO, Branch, dan Segmen terisi otomatis — masih bisa diubah.";
            this.regenerateName();
        } catch (e) {
            if (!currentRequest()) return;
            this.lookup.error = true;
            this.lookup.message =
                "Terjadi kesalahan jaringan saat mengambil data tiket.";
        } finally {
            if (currentRequest()) this.lookup.loading = false;
        }
    },

    resetIncidentLookup() {
        this.lookupRequestId++;
        Object.assign(this.lookup, {
            loading: false, error: false, notFound: false, message: "",
            warnings: [], duplicate: null, validation: null, lastQuery: null,
            validationFor: null, found: false,
        });
        this.resetLookupSummary();
    },

    markManualIncident() {
        this.lookup.validation = { valid: true };
        this.lookup.mode = "manual";
        this.lookup.summaryTitle = "Nomor INP manual";
        this.lookup.summaryText = `${this.form.incident} · lengkapi STO, Branch, dan Segmen secara manual.`;
    },

    normalizeIhldId(value) {
        return String(value ?? "").trim().replace(/\s+/gu, " ").toUpperCase();
    },

    scheduleIhldCheck() {
        window.clearTimeout(this.ihldCheckTimer);
        this.ihldCheckRequestId++;
        const value = this.normalizeIhldId(this.form.ihld_id);
        Object.assign(this.ihldCheck, {
            loading: false,
            error: false,
            available: value === "" ? true : null,
            message: "",
            lastValue: value === "" ? "" : "",
        });
        if (!value || !this.ihldIdEndpoint) return;

        this.ihldCheckTimer = window.setTimeout(() => this.checkIhldId(), 350);
    },

    async checkIhldId() {
        window.clearTimeout(this.ihldCheckTimer);
        const value = this.normalizeIhldId(this.form.ihld_id);
        if (!value) {
            Object.assign(this.ihldCheck, { loading: false, error: false, available: true, message: "", lastValue: "" });
            return true;
        }

        const requestId = ++this.ihldCheckRequestId;
        const isCurrent = () => requestId === this.ihldCheckRequestId && value === this.normalizeIhldId(this.form.ihld_id);
        Object.assign(this.ihldCheck, { loading: true, error: false, available: null, message: "" });

        try {
            const url = new URL(this.ihldIdEndpoint, window.location.origin);
            url.searchParams.set("ihld_id", value);
            if (this.ignoreIhldLopId) url.searchParams.set("ignore_lop_id", String(this.ignoreIhldLopId));
            const response = await fetch(url, {
                credentials: "same-origin",
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(data.message || "Pengecekan ID IHLD gagal.");
            if (!isCurrent()) return false;

            Object.assign(this.ihldCheck, {
                loading: false,
                error: false,
                available: data.available === true,
                message: data.message || "",
                lastValue: value,
            });

            return data.available === true;
        } catch (error) {
            if (!isCurrent()) return false;
            Object.assign(this.ihldCheck, {
                loading: false,
                error: true,
                available: null,
                message: error?.message || "Pengecekan ID IHLD gagal. Validasi akhir tetap dilakukan saat disimpan.",
                lastValue: value,
            });

            // Keep submission available; server-side validation is authoritative.
            return true;
        }
    },

    async submitLop(event) {
        const ihldId = this.normalizeIhldId(this.form.ihld_id);
        if (ihldId && (this.ihldCheck.lastValue !== ihldId || this.ihldCheck.loading)) {
            event.preventDefault();
            const available = await this.checkIhldId();
            if (available && (!this.validateIncident || this.canSubmitLop)) {
                event.target.requestSubmit();
            }
            return;
        }
        if (this.ihldCheck.available === false) {
            event.preventDefault();
            return;
        }
        if (!this.validateIncident) return;
        if (!this.canSubmitLop) {
            event.preventDefault();
            return;
        }
        if (!String(this.form.incident || "").trim()) {
            event.preventDefault();
            await this.generateManualIncident();
            if (this.form.incident) this.$nextTick(() => event.target.requestSubmit());
        }
    },

    async generateManualIncident() {
        if (!this.form.program_type || this.manualGen.loading) return;

        if (
            ["relok_utilitas", "relok_tiang"].includes(this.form.program_type) &&
            !this.form.branch
        ) {
            this.manualGen.message =
                "Pilih Area → Branch → STO terlebih dahulu sebelum generate INP.";
            return;
        }

        this.manualGen.loading = true;
        this.manualGen.message = "";

        try {
            const params = new URLSearchParams({
                program_type: this.form.program_type,
            });
            if (this.form.branch) params.set("branch", this.form.branch);
            if (this.form.sto) params.set("sto", this.form.sto);
            const res = await fetch(
                `/lop/manual-incident?${params.toString()}`,
                {
                    headers: { Accept: "application/json" },
                },
            );
            const json = await res.json();

            if (!res.ok || !json.ok) {
                this.manualGen.message =
                    json.message || "Gagal membuat nomor tiket manual.";
                return;
            }

            this.form.incident = json.incident;
            this.form.ticket_summary = "";
            this.applyDatek(null);
            this.lookup.notFound = false;
            this.lookup.error = false;
            this.lookup.warnings = [];
            this.lookup.duplicate = null;
            this.lookup.lastQuery = null;
            this.lookup.message = "";
            this.markManualIncident();
            this.regenerateName();
        } catch (e) {
            this.manualGen.message =
                "Terjadi kesalahan jaringan saat membuat nomor manual.";
        } finally {
            this.manualGen.loading = false;
        }
    },

    resetLookupSummary() {
        this.lookup.mode = null;
        this.lookup.summaryTitle = "";
        this.lookup.summaryText = "";
    },

    hydrateDatekText() {
        const d = this.form.datek;
        this.datekText.odc = (d.odc || []).join("\n");
        this.datekText.odp = (d.odp || []).join("\n");
        this.datekText.kabel = (d.kabel || []).join("\n");
        this.datekText.gpon = (d.gpon || [])
            .map((g) =>
                [g.name || "", g.ip || "", (g.ports || []).join(",")].join(
                    " | ",
                ),
            )
            .join("\n");
    },

    linesToList(text) {
        return String(text || "")
            .split("\n")
            .map((l) => l.trim())
            .filter(Boolean);
    },

    datekForSubmit() {
        const d = this.form.datek;
        const gpon = this.linesToList(this.datekText.gpon)
            .map((line) => {
                const [name = "", ip = "", ports = ""] = line
                    .split("|")
                    .map((s) => s.trim());
                return {
                    name,
                    ip,
                    ports: ports
                        .split(",")
                        .map((p) => p.trim())
                        .filter(Boolean),
                };
            })
            .filter((g) => g.name || g.ip || g.ports.length);

        return {
            kategori: d.kategori || "",
            odc: this.linesToList(this.datekText.odc),
            odp: this.linesToList(this.datekText.odp),
            gpon,
            kabel: this.linesToList(this.datekText.kabel),
            ip: Array.isArray(d.ip) ? d.ip : [],
            olt: Boolean(d.olt),
            rca: d.rca || "",
            est: d.est || "",
            pic: { nama: d.pic?.nama || "", telp: d.pic?.telp || "" },
        };
    },

    datekKosong() {
        return (
            !this.datekText.odc.trim() &&
            !this.datekText.odp.trim() &&
            !this.datekText.gpon.trim() &&
            !this.datekText.kabel.trim()
        );
    },

    applyDatek(raw) {
        this.form.datek = normalizeDatek(raw);
        this.hydrateDatekText();
    },

    async parseDatekUlang() {
        if (this.datekParsing) return;
        this.datekParsing = true;
        try {
            const res = await fetch(
                `/lop/parse-datek?summary=${encodeURIComponent(this.form.ticket_summary || "")}`,
                {
                    headers: { Accept: "application/json" },
                },
            );
            if (res.ok) this.applyDatek(await res.json());
        } catch (e) {
            // diamkan - field tetap dapat diisi manual
        } finally {
            this.datekParsing = false;
        }
    },

    // --- Segment combobox helpers ---
    segmentOptions() {
        return Object.entries(this.segmentLabels).map(([value, label]) => ({
            value,
            label,
        }));
    },

    filteredSegments() {
        const q = String(this.segmentQuery ?? "")
            .toLowerCase()
            .trim();
        const opts = this.segmentOptions();
        if (!q) return opts;
        return opts.filter(
            (o) =>
                o.value.toLowerCase().includes(q) ||
                String(o.label).toLowerCase().includes(q),
        );
    },

    isSegmentSelected(value) {
        return (
            Array.isArray(this.form.segments) &&
            this.form.segments.includes(value)
        );
    },

    toggleSegment(value) {
        const val = String(value).toLowerCase().trim();
        if (!val) return;
        const idx = this.form.segments.indexOf(val);
        if (idx >= 0) {
            this.form.segments.splice(idx, 1);
        } else {
            if (this.form.segments.length >= this.maxSegments) return;
            this.form.segments.push(val);
            // keep single sync for fallback
            if (!this.form.segment) this.form.segment = val;
        }
        this.regenerateName();
    },

    onAreaChange() {
        const ok = this.filteredBranches.some(
            (b) => b.name === this.form.branch,
        );
        if (!ok) {
            this.form.branch = "";
            this.form.sto = "";
        }
        this.regenerateName();
    },

    onBranchChange() {
        const ok = this.filteredServiceAreas.some(
            (sa) => sa.workzone === this.form.sto,
        );
        if (!ok) {
            this.form.sto = "";
        }
        this.regenerateName();
    },

    segmentLabel(value) {
        return this.segmentLabels[value] ?? String(value ?? "").toUpperCase();
    },

    markNameEdited() {
        this.nameManuallyEdited = true;
    },

    token(value, uppercase = false) {
        const normalized = String(value ?? "")
            .trim()
            .replace(/[^\p{L}\p{N}]+/gu, "_")
            .replace(/^_+|_+$/g, "");
        return uppercase ? normalized.toUpperCase() : normalized;
    },

    programLabel(value) {
        return (
            {
                recovery: "QE Recovery",
                preventive: "QE Preventive",
                relok_utilitas: "QE Relok Utilitas",
                relok_tiang: "QE Relok Tiang",
            }[value] ?? ""
        );
    },
});

window.lopReportModal = () => ({
    lopId: null,
    lopInfo: {},
    reportType: "boq", // boq | sisa
    loading: false,
    error: "",
    priced: false,
    packageInfo: null,
    columns: {},
    lines: [],
    grand: {
        qty: 0,
        qty_actual: 0,
        sisa: 0,
        total_actual: 0,
        nilai_sisa: 0,
        not_recapped_count: 0,
        price_missing_count: 0,
    },

    get title() {
        return this.reportType === "boq" ? "BOQ Actual" : "Sisa Material";
    },

    get isEmpty() {
        return !this.loading && !this.error && this.lines.length === 0;
    },

    isEmpty() {
        return this.lines.length === 0;
    },

    async openReport(detail) {
        // detail: {id, type: 'boq'|'sisa'}
        const id = detail?.id;
        const type = detail?.type || "boq";
        if (!id) return;
        this.lopId = id;
        this.reportType = type;
        this.lopInfo = {
            incident: detail.incident || "",
            nama_lop: detail.nama || "",
            branch: detail.branch || "",
            program: detail.program || "",
        };
        // jika detail sudah bawa info lop, pakai; else fetch akan isi
        this.$refs.dialog?.showModal();
        document.body.classList.add("overflow-hidden");
        await this.fetchReport();
    },

    closeReport() {
        document.body.classList.remove("overflow-hidden");
        // keep data for next open cache? clear after close
    },

    async switchReport(type) {
        if (type === this.reportType) return;
        this.reportType = type;
        await this.fetchReport();
    },

    async fetchReport() {
        if (!this.lopId) return;
        this.loading = true;
        this.error = "";
        try {
            const url = `/reports/lop/${this.lopId}/${this.reportType === "boq" ? "boq-actual" : "sisa-material"}?json=1`;
            const res = await fetch(url, {
                headers: { Accept: "application/json" },
            });
            if (!res.ok) {
                const txt = await res.text();
                let msg = `Gagal (${res.status})`;
                try {
                    const j = JSON.parse(txt);
                    msg = j.message || msg;
                } catch (_) {}
                throw new Error(msg);
            }
            const json = await res.json();
            // json: {report, lop, priced, package, columns, groups, grand}
            this.priced = !!json.priced;
            this.packageInfo = json.package || null;
            this.columns = json.columns || {};
            // groups: perLop single group {lines, subtotal, lop}
            const groups = Array.isArray(json.groups) ? json.groups : [];
            const first = groups[0];
            this.lines = first?.lines || [];
            this.grand = json.grand || this.grand;
            // update lopInfo dari json jika kosong
            if (json.lop) {
                this.lopInfo = {
                    incident: json.lop.incident || this.lopInfo.incident,
                    nama_lop: json.lop.nama_lop || this.lopInfo.nama_lop,
                    branch: json.lop.branch || this.lopInfo.branch,
                    program: json.lop.program || this.lopInfo.program,
                };
            }
        } catch (e) {
            this.error = e?.message || "Gagal memuat laporan";
            this.lines = [];
        } finally {
            this.loading = false;
        }
    },

    retry() {
        this.fetchReport();
    },

    exportUrl(format) {
        if (!this.lopId) return "#";
        const base = `/reports/lop/${this.lopId}/${this.reportType === "boq" ? "boq-actual" : "sisa-material"}/export`;
        return `${base}?format=${format}`;
    },

    doPrint() {
        // cetak isi modal saja
        const dlg = this.$refs.dialog;
        if (!dlg) return;
        const content =
            dlg.querySelector(".overflow-y-auto")?.innerHTML || dlg.innerHTML;
        const w = window.open("", "_blank");
        if (!w) return;
        w.document.write(
            `<html><head><title>${this.title} - ${this.lopInfo.incident || ""}</title><style>body{font-family:Inter,system-ui,sans-serif;padding:24px} table{width:100%;border-collapse:collapse} th,td{border:1px solid #e5e7eb;padding:8px;font-size:12px} th{background:#f9fafb}</style></head><body><h1>${this.title}</h1><p>${this.lopInfo.incident || ""} · ${this.lopInfo.nama_lop || ""}</p>${content}</body></html>`,
        );
        w.document.close();
        w.focus();
        w.print();
    },

    formatNumber(v) {
        if (v == null || v === "") return "—";
        const n = Number(v);
        if (Number.isNaN(n)) return String(v);
        return n.toLocaleString("id-ID", { maximumFractionDigits: 2 });
    },

    formatMoney(v) {
        if (v == null || v === "") return "—";
        const n = Number(v);
        if (Number.isNaN(n)) return String(v);
        return "Rp " + n.toLocaleString("id-ID");
    },
});

// Detail LOP — tab Material & Laporan tanpa scroll horizontal, view only (dipakai di lop-detail-modal)
window.detailLaporanTab = (lopId, hasPlan = false) => ({
    tab: "overview",
    hasPlan,
    type: hasPlan ? "plan" : "actual",
    loading: false,
    error: "",
    priced: false,
    packageInfo: null,
    lines: [],
    grand: {
        qty: 0,
        qty_actual: 0,
        sisa: 0,
        total_plan: 0,
        total_actual: 0,
        nilai_sisa: 0,
        not_recapped_count: 0,
        price_missing_count: 0,
    },
    _fetched: { plan: false, actual: false, sisa: false },

    async fetchIfNeeded(t) {
        const key = t || this.type;
        if (this._fetched[key]) return;
        await this.fetchReport(key);
    },

    async switchType(t) {
        this.type = t;
        await this.fetchIfNeeded(t);
    },

    async fetchReport(t) {
        const type = t || this.type;
        this.loading = true;
        this.error = "";

        try {
            const endpoint =
                type === "plan"
                    ? "boq-plan"
                    : type === "actual"
                      ? "boq-actual"
                      : "sisa-material";
            const url = `/reports/lop/${lopId}/${endpoint}?json=1`;
            const res = await fetch(url, {
                headers: { Accept: "application/json" },
            });
            if (!res.ok) {
                const txt = await res.text();
                let msg = `Gagal (${res.status})`;
                try {
                    const j = JSON.parse(txt);
                    msg = j.message || msg;
                } catch (_) {}
                throw new Error(msg);
            }
            const json = await res.json();
            this.hasPlan = !!json.has_plan;
            this.priced = !!json.priced;
            this.packageInfo = json.package || null;
            const groups = Array.isArray(json.groups) ? json.groups : [];
            this.lines = groups[0]?.lines || [];
            this.grand = json.grand || this.grand;
            this._fetched[type] = true;
        } catch (e) {
            this.error = e?.message || "Gagal memuat laporan";
            this.lines = [];
        } finally {
            this.loading = false;
        }
    },

    retry() {
        this._fetched[this.type] = false;
        this.fetchReport(this.type);
    },

    emptyTitle() {
        if (this.type === "plan") return "BOQ Plan belum tersedia";
        if (this.type === "sisa") return "Belum ada data sisa material";
        return "BOQ Actual belum tersedia";
    },

    emptyDescription() {
        if (this.type === "plan")
            return "Import BOQ terlebih dahulu untuk menampilkan acuan pekerjaan.";
        return "Teknisi belum mengisi reservasi atau rekap qty aktual untuk LOP ini.";
    },

    formatNumber(v) {
        if (v == null || v === "") return "—";
        const n = Number(v);
        if (Number.isNaN(n)) return String(v);
        return n.toLocaleString("id-ID", { maximumFractionDigits: 2 });
    },

    formatMoney(v) {
        if (v == null || v === "") return "—";
        const n = Number(v);
        if (Number.isNaN(n)) return String(v);
        return "Rp " + n.toLocaleString("id-ID");
    },
});

window.boqEditor = (encodedItems, encodedOptions, settings = {}) => {
    const initialItems = JSON.parse(atob(encodedItems));
    const sharedOptions =
        encodedOptions ||
        document.querySelector("[data-boq-options]")?.dataset.boqOptions ||
        btoa("[]");
    const withSearch = (items) =>
        items.map((item) => ({ ...item, search: "", open: false }));

    // Every BOQ row uses the same immutable master catalog. Decode and
    // normalize it once, instead of allocating thousands of objects per row.
    if (window.boqEditor.catalog?.encoded !== sharedOptions) {
        const values = JSON.parse(atob(sharedOptions)).map(option => Object.freeze({ ...option }));
        window.boqEditor.catalog = {
            encoded: sharedOptions,
            values: Object.freeze(values),
            searchTerms: new Map(values.map(option => [String(option.id),
                [option.code, option.name, option.unit, option.type].filter(Boolean)
                    .map(value => String(value).toLocaleLowerCase("id-ID")),
            ])),
        };
    }
    const catalog = window.boqEditor.catalog;
    const options = settings.materialOnly
        ? catalog.values.filter(option => option.type === 'MATERIAL' || (settings.allServices && option.type === 'JASA'))
        : catalog.values;
    const optionsById = new Map(options.map(option => [String(option.id), option]));

    return {
        detail: false,
        edit: false,
        remove: false,
        saveConfirm: false,
        dropConfirm: false,
        pendingDropIndex: null,
        originalItems: initialItems,
        maxItems: settings.maxItems ?? 300,
        items: withSearch(JSON.parse(JSON.stringify(initialItems))),
        // Daftar master designator disisipkan sekali per halaman, bukan sekali
        // untuk setiap baris BOQ. Ini menjaga HTML tetap kecil saat pagination penuh.
        options,

        openEdit() {
            this.items = withSearch(
                JSON.parse(JSON.stringify(this.originalItems)),
            );
            this.edit = true;
        },

        closeEdit() {
            this.edit = false;
            this.saveConfirm = false;
            this.dropConfirm = false;
            this.pendingDropIndex = null;
        },

        add() {
            if (this.items.length >= this.maxItems) return;
            this.items.forEach((item) => {
                item.open = false;
            });
            this.items.push({
                designator_id: "",
                qty: 1,
                unit_price: 0,
                search: "",
                open: true,
            });
        },

        filteredOptions(search, selectedId) {
            const term = String(search || "")
                .trim()
                .toLocaleLowerCase("id-ID");
            const selected = optionsById.get(String(selectedId));
            let matches = [];

            if (term) {
                for (const option of this.options) {
                    if (catalog.searchTerms.get(String(option.id)).some(value => value.includes(term))) matches.push(option);
                    if (matches.length >= 60) break;
                }
            } else {
                matches = this.options.slice(0, 30);
            }

            if (selected) {
                matches = [
                    selected,
                    ...matches.filter(
                        (option) => String(option.id) !== String(selected.id),
                    ),
                ];
            }

            return matches.slice(0, 60);
        },

        selectedCode(selectedId) {
            const selected = optionsById.get(String(selectedId));
            const legacy = this.items.find(
                (item) => String(item.designator_id) === String(selectedId),
            );

            return selected
                ? `${selected.code} · ${selected.name}`
                : legacy?.code
                  ? `${legacy.code} · ${legacy.name}`
                  : "Belum memilih designator";
        },

        selectedOptionLabel(selectedId) {
            const selected = optionsById.get(String(selectedId));
            const legacy = this.items.find(
                (item) => String(item.designator_id) === String(selectedId),
            );

            return selected
                ? `${selected.code} · ${selected.name}`
                : legacy?.code
                  ? `${legacy.code} · ${legacy.name}`
                  : "Pilih designator";
        },

        toggleOptions(targetItem) {
            const willOpen = !targetItem.open;
            this.items.forEach((item) => {
                item.open = false;
                item.search = "";
            });
            targetItem.open = willOpen;
        },

        selectOption(item, option) {
            item.designator_id = String(option.id);
            item.search = "";
            item.open = false;
        },

        optionUsedByOther(optionId, currentIndex) {
            return this.items.some(
                (item, index) =>
                    index !== currentIndex &&
                    String(item.designator_id) === String(optionId),
            );
        },

        searchHint(search, selectedId) {
            const term = String(search || "").trim();
            const resultCount = this.filteredOptions(term, selectedId).length;

            if (term) {
                return resultCount
                    ? `${resultCount} hasil ditemukan.`
                    : "Tidak ada hasil. Coba kata kunci lain.";
            }

            return "Menampilkan 30 designator awal. Ketik kata kunci untuk hasil yang lebih spesifik.";
        },

        requestDrop(index) {
            if (this.items.length <= 1 || this.items[index]?.can_delete === false) return;
            this.pendingDropIndex = index;
            this.dropConfirm = true;
        },

        confirmDrop() {
            if (this.pendingDropIndex !== null && this.items.length > 1 && this.items[this.pendingDropIndex]?.can_delete !== false) {
                this.items.splice(this.pendingDropIndex, 1);
            }
            this.pendingDropIndex = null;
            this.dropConfirm = false;
        },
    };
};

window.importUploadForm = (action) => ({
    action,
    fileName: "",
    uploading: false,
    uploadPercent: 0,
    phase: "Pilih file untuk memulai",
    error: "",

    selectFile(event) {
        this.fileName = event.target.files?.[0]?.name || "";
        this.error = "";
        this.uploadPercent = 0;
        this.phase = this.fileName
            ? "File siap diunggah"
            : "Pilih file untuk memulai";
    },

    submit(event) {
        if (this.uploading) return;

        const form = event.currentTarget;
        if (!form.reportValidity()) return;

        this.uploading = true;
        this.uploadPercent = 0;
        this.error = "";
        this.phase = "Mengunggah file";

        const xhr = new XMLHttpRequest();
        const uploadUrl = new URL(this.action, window.location.origin);
        xhr.open("POST", uploadUrl.pathname + uploadUrl.search);
        xhr.timeout = 180000;
        xhr.setRequestHeader("Accept", "application/json");
        xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
        xhr.upload.onprogress = (progress) => {
            if (progress.lengthComputable) {
                this.uploadPercent = Math.round(
                    (progress.loaded / progress.total) * 100,
                );
            }
        };
        xhr.onload = () => {
            let payload = {};
            try {
                payload = JSON.parse(xhr.responseText);
            } catch (_) {}

            if (xhr.status >= 200 && xhr.status < 300 && payload.result_url) {
                this.uploadPercent = 100;
                this.phase = "Upload selesai · membuka progres antrean";
                window.location.assign(payload.result_url);
                return;
            }

            const firstError = Object.values(payload.errors || {})[0]?.[0];
            this.error =
                firstError ||
                payload.message ||
                `Upload gagal (${xhr.status}).`;
            this.uploading = false;
            this.phase = "Upload belum berhasil";
        };
        xhr.onerror = () => {
            this.error =
                "Upload tidak mencapai server. Periksa koneksi, konfigurasi HTTPS/domain, serta batas upload web server.";
            this.uploading = false;
            this.phase = "Upload belum berhasil";
        };
        xhr.ontimeout = () => {
            this.error =
                "Upload melewati batas waktu. Periksa koneksi lalu coba kembali.";
            this.uploading = false;
            this.phase = "Upload belum berhasil";
        };
        xhr.send(new FormData(form));
    },
});

window.importBatchProgress = (options = {}) => ({
    statusUrl: options.statusUrl,
    status: options.status || "queued",
    total: Number(options.total || 0),
    success: Number(options.success || 0),
    failed: Number(options.failed || 0),
    skipped: Number(options.skipped || 0),
    processed: Number(options.processed || 0),
    percentage: Number(options.percentage || 0),
    finished: Boolean(options.finished),
    reloadOnFinish: Boolean(options.reloadOnFinish),
    pollTimer: null,
    pollError: false,

    get statusLabel() {
        return (
            {
                queued: "Menunggu antrean",
                processing: "Sedang diproses",
                completed: "Selesai",
                partial: "Selesai sebagian",
                failed: "Gagal",
            }[this.status] || this.status
        );
    },

    start() {
        if (!this.finished) this.schedule(250);
    },

    schedule(delay = 1800) {
        clearTimeout(this.pollTimer);
        this.pollTimer = setTimeout(() => this.refresh(), delay);
    },

    async refresh() {
        try {
            const response = await fetch(this.statusUrl, {
                headers: { Accept: "application/json" },
            });
            if (!response.ok) throw new Error(`Status ${response.status}`);
            const data = await response.json();
            const wasFinished = this.finished;
            this.status = data.status;
            this.total = Number(data.total_rows || 0);
            this.success = Number(data.success_rows || 0);
            this.failed = Number(data.failed_rows || 0);
            this.skipped = Number(data.skipped_rows || 0);
            this.processed = Number(data.processed_rows || 0);
            this.percentage = Number(data.percentage || 0);
            this.finished = Boolean(data.finished);
            this.pollError = false;

            if (this.finished && !wasFinished && this.reloadOnFinish) {
                window.location.reload();
                return;
            }
        } catch (_) {
            this.pollError = true;
        }

        if (!this.finished) this.schedule(this.pollError ? 4000 : 1800);
    },
});

window.dashboardMonitoring = () => ({
    movement: "all",
    region: "",
    search: "",
    visible(name, region, moving) {
        return (
            (!this.region || region === this.region) &&
            (this.movement === "all" ||
                (this.movement === "moving" ? moving : !moving)) &&
            name
                .toLocaleLowerCase("id-ID")
                .includes(this.search.trim().toLocaleLowerCase("id-ID"))
        );
    },
    hasVisible(rows) {
        return rows.some((row) =>
            this.visible(row.name, row.region, row.moving),
        );
    },
});

window.dashboardLopActivity = (endpoint, date) => ({
    activityExpanded: false,
    activityLoaded: false,
    activityLoading: false,
    activityError: "",
    activityEvents: [],
    activityPage: 1,
    activityLastPage: 1,
    async toggleActivity() {
        this.activityExpanded = !this.activityExpanded;
        if (
            this.activityExpanded &&
            !this.activityLoaded &&
            !this.activityLoading
        )
            await this.loadActivity(1);
    },
    async loadActivity(page = 1) {
        if (this.activityLoading) return;
        this.activityLoading = true;
        this.activityError = "";
        const url = new URL(endpoint, window.location.origin);
        url.searchParams.set("date", date);
        url.searchParams.set("page", page);
        try {
            const response = await fetch(url, {
                headers: { Accept: "application/json" },
            });
            if (!response.ok)
                throw new Error(
                    "Riwayat tidak dapat dimuat. Silakan coba kembali.",
                );
            const data = await response.json();
            this.activityEvents = data.data || [];
            this.activityPage = Number(data.page || 1);
            this.activityLastPage = Number(data.last_page || 1);
            this.activityLoaded = true;
        } catch (error) {
            this.activityError = error.message;
        } finally {
            this.activityLoading = false;
        }
    },
});

window.dashboardBranchMonitoring = (
    endpoint,
    filters,
    initialMovement = "",
) => ({
    expanded: false,
    loaded: false,
    loading: false,
    error: "",
    lops: [],
    total: 0,
    page: 1,
    lastPage: 1,
    lopMovement: initialMovement,
    lopSearch: "",
    requestId: 0,
    toggle() {
        this.expanded = !this.expanded;
        if (this.expanded && !this.loaded && !this.loading) this.load(1);
    },
    async load(page = 1) {
        const requestId = ++this.requestId;
        this.loading = true;
        this.error = "";
        const url = new URL(endpoint, window.location.origin);
        Object.entries({
            ...filters,
            movement: this.lopMovement,
            q: this.lopSearch.trim(),
            page,
        }).forEach(([key, value]) => {
            if (value !== "" && value != null) url.searchParams.set(key, value);
        });
        try {
            const response = await fetch(url, {
                headers: { Accept: "application/json" },
            });
            if (!response.ok)
                throw new Error(
                    "Rincian tidak dapat dimuat. Silakan coba kembali.",
                );
            const data = await response.json();
            if (requestId !== this.requestId) return;
            this.lops = data.data || [];
            this.total = Number(data.total || 0);
            this.page = Number(data.page || 1);
            this.lastPage = Number(data.last_page || 1);
            this.loaded = true;
        } catch (error) {
            if (requestId === this.requestId) this.error = error.message;
        } finally {
            if (requestId === this.requestId) this.loading = false;
        }
    },
});

window.dashboardRegionCapture = (regionName = "", targetSelector = "") => ({
    format: "png",
    capturing: false,
    captureError: "",

    filename() {
        const slug =
            String(regionName || "region")
                .toLowerCase()
                .normalize("NFKD")
                .replace(/[^a-z0-9]+/g, "-")
                .replace(/^-+|-+$/g, "") || "region";
        const date = new Date().toISOString().slice(0, 10);

        return `${slug}-${date}.${this.format === "jpeg" ? "jpg" : "png"}`;
    },

    async download() {
        if (this.capturing) return;

        const node =
            this.$refs?.captureArea ||
            (targetSelector ? document.querySelector(targetSelector) : null);
        if (!node) return;

        this.capturing = true;
        this.captureError = "";
        let holder = null;

        try {
            const background = (() => {
                let element = node;
                while (element) {
                    const color = getComputedStyle(element).backgroundColor;
                    if (
                        color &&
                        color !== "rgba(0, 0, 0, 0)" &&
                        color !== "transparent"
                    ) {
                        return color;
                    }
                    element = element.parentElement;
                }

                return document.documentElement?.classList?.contains("dark")
                    ? "#0d1117"
                    : "#ffffff";
            })();

            // Direktif Alpine (@click, :class, x-...) bukan nama atribut XML
            // yang valid, sehingga SVG gagal dimuat bila ikut diserialisasi.
            // Sanitasi dilakukan pada clone agar DOM/Alpine tidak terganggu.
            const clone = node.cloneNode(true);
            clone.removeAttribute("id");
            [clone, ...(clone.querySelectorAll?.("*") || [])].forEach(
                (element) => {
                    if (!element?.attributes) return;

                    Array.from(element.attributes).forEach((attribute) => {
                        const name = attribute.name;
                        if (
                            name.startsWith("x-") ||
                            name.startsWith("@") ||
                            name.startsWith(":")
                        ) {
                            element.removeAttribute(name);
                        }
                    });
                },
            );

            // Elemen yang dikecualikan dari gambar juga harus dikeluarkan
            // dari layout clone agar tidak menyisakan ruang dan memotong judul.
            clone
                .querySelectorAll?.("[data-capture-ignore]")
                .forEach((element) => element.remove());
            clone.querySelectorAll?.("[x-show]").forEach((element) => {
                if (element.style.display === "none") {
                    element.setAttribute("data-capture-expand", "");
                }
            });
            clone.querySelectorAll?.("[data-capture-expand]").forEach((row) => {
                row.style.removeProperty("display");
                row.removeAttribute("data-capture-expand");
            });
            clone
                .querySelectorAll?.("[data-capture-full-label]")
                .forEach((label) => {
                    label.classList.remove("truncate");
                    Object.assign(label.style, {
                        width: "max-content",
                        maxWidth: "none",
                        overflow: "visible",
                        textOverflow: "clip",
                        whiteSpace: "nowrap",
                    });
                    if (label.parentElement) {
                        Object.assign(label.parentElement.style, {
                            width: "max-content",
                            maxWidth: "none",
                            flex: "0 0 auto",
                        });
                    }
                });

            const originalWidth = Math.ceil(
                node.getBoundingClientRect().width,
            );
            clone.style.width = `${originalWidth}px`;
            clone.style.maxWidth = "none";
            clone.style.margin = "0";
            clone.style.pointerEvents = "none";

            holder = document.createElement("div");
            holder.style.cssText =
                "position:fixed;left:-200000px;top:0;width:0;height:0;overflow:visible;pointer-events:none;";
            holder.setAttribute("aria-hidden", "true");
            holder.appendChild(clone);
            document.body.appendChild(holder);

            // Tabel matriks lebih lebar dari kartu pada layar sempit. Saat
            // dicapture, lebarkan clone agar semua kolom masuk dan area scroll
            // tidak ikut tergambar.
            const table = clone.querySelector?.("table");
            if (table) {
                const scrollArea = table.closest?.(".overflow-x-auto");
                if (scrollArea) {
                    scrollArea.style.overflow = "visible";
                }

                // Nama branch/service area tetap satu baris saat dicapture.
                clone
                    .querySelectorAll?.("button .wrap-break-word")
                    .forEach((label) => {
                        label.style.whiteSpace = "nowrap";
                        label.style.wordBreak = "normal";
                        label.style.overflowWrap = "normal";
                    });

                table.style.width = "max-content";
                table.style.minWidth = "max-content";
                const naturalWidth = Math.ceil(
                    table.getBoundingClientRect().width,
                );
                const captureWidth = Math.max(originalWidth, naturalWidth + 2);

                clone.style.width = `${captureWidth}px`;
                table.style.width = "100%";
                table.style.minWidth = `${naturalWidth}px`;
            }

            const options = {
                pixelRatio: 2,
                cacheBust: true,
                skipFonts: true,
                backgroundColor: background,
                filter: (element) =>
                    !element.hasAttribute?.("data-capture-ignore"),
            };

            const { toJpeg, toPng } = await import("html-to-image");
            const render = (renderOptions) =>
                this.format === "jpeg"
                    ? toJpeg(clone, { ...renderOptions, quality: 0.95 })
                    : toPng(clone, renderOptions);
            let dataUrl;
            try {
                dataUrl = await render(options);
            } catch (firstError) {
                // Ukuran canvas atau resource tertentu bisa gagal pada
                // perangkat dengan batas memori rendah; coba rasio lebih kecil.
                console.error(
                    "Gagal membuat gambar region dashboard (mencoba ulang)",
                    firstError,
                );
                dataUrl = await render({ ...options, pixelRatio: 1 });
            }

            const link = document.createElement("a");
            link.download = this.filename();
            link.href = dataUrl;
            link.click();
        } catch (error) {
            console.error("Gagal membuat gambar region dashboard", error);
            this.captureError = "Gagal membuat gambar. Coba lagi.";
        } finally {
            holder?.remove();
            this.capturing = false;
        }
    },
});

window.dashboardMatrixModal = (
    endpoint,
    initialTab = "status",
    monitoringSummaryEndpoint = "",
    monitoringFilters = {},
    monitoringDate = "",
    incidentCoverageEndpoint = "",
    aissSummaryEndpoint = "",
    aissSyncEndpoint = "",
    aissLopEndpoint = "",
    aissLopExportEndpoint = "",
) => ({
    dashboardTab: initialTab,
    monitoringSummaryEndpoint,
    monitoringFilters,
    monitoringDate,
    monitoringSummaryHtml: "",
    monitoringSummaryLoaded: initialTab === "summary",
    monitoringSummaryLoading: false,
    monitoringSummaryError: "",
    incidentCoverageEndpoint,
    incidentCoverageLoaded: false,
    incidentCoverageLoading: false,
    aissSummaryEndpoint,
    aissSummaryHtml: "",
    aissSummaryLoaded: false,
    aissSummaryLoading: false,
    aissSummaryError: "",
    aissBudgetType: "OPEX",
    aissSyncEndpoint,
    aissSyncSubmitting: false,
    aissSyncPolling: false,
    aissSyncMessage: "",
    aissLopEndpoint,
    aissLopExportEndpoint,
    aissLopModalOpen: false,
    aissLopLoading: false,
    aissLopError: "",
    aissLopRows: [],
    aissLopPage: 1,
    aissLopLastPage: 1,
    aissLopTotal: 0,
    aissLopModalTitle: "Daftar LOP",
    aissLopCriteria: { status: "__ALL__", month: "", branchKey: "", branchLabel: "" },
    init() {
        this.loadIncidentCoverage();
        if (this.dashboardTab === "summary") {
            this.loadMonitoringSummary();
        } else if (this.dashboardTab === "aiss") {
            this.loadAissSummary();
        }
    },
    async loadIncidentCoverage() {
        if (
            this.incidentCoverageLoaded ||
            this.incidentCoverageLoading ||
            !this.incidentCoverageEndpoint
        ) {
            return;
        }

        this.incidentCoverageLoading = true;
        try {
            const coverageUrl = new URL(this.incidentCoverageEndpoint, window.location.origin);
            ["period", "month", "date_from", "date_to"].forEach((key) => {
                const value = this.monitoringFilters[key];
                if (value) coverageUrl.searchParams.set(key, value);
            });
            const response = await fetch(coverageUrl, {
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });
            if (!response.ok) {
                throw new Error("Data incident gagal dimuat.");
            }
            this.applyIncidentCoverage(await response.json());
        } catch (error) {
            this.markIncidentCoverageUnavailable();
        } finally {
            this.incidentCoverageLoading = false;
        }
    },
    applyIncidentCoverage(data) {
        if (!data || data.available === false) {
            this.markIncidentCoverageUnavailable();
            return;
        }

        const branchCounts = data.branch || {};
        const areaCounts = data.service_area || {};
        const format = (value) => Number(value || 0).toLocaleString("id-ID");

        document
            .querySelectorAll("[data-incident-count-branch]")
            .forEach((element) => {
                const value = branchCounts[element.dataset.incidentCountBranch];
                element.textContent = format(value);
                element.title =
                    element.dataset.incidentCountTitle ||
                    "Buka incident belum memiliki LOP";
                this.toggleIncidentCountMuted(element, Number(value || 0) === 0);
            });

        document
            .querySelectorAll("[data-incident-count-service-area]")
            .forEach((element) => {
                const value =
                    areaCounts[element.dataset.incidentCountServiceArea];
                element.textContent = format(value);
                element.title =
                    element.dataset.incidentCountTitle ||
                    "Buka incident belum memiliki LOP";
                this.toggleIncidentCountMuted(element, Number(value || 0) === 0);
            });

        document
            .querySelectorAll("[data-incident-count-group]")
            .forEach((element) => {
                const total = (element.dataset.serviceAreas || "")
                    .split(",")
                    .filter(Boolean)
                    .reduce(
                        (sum, id) => sum + Number(areaCounts[id] || 0),
                        0,
                    );
                element.textContent = format(total);
                element.title =
                    element.dataset.incidentCountTitle ||
                    "Total incident belum memiliki LOP";
                this.toggleIncidentCountMuted(element, total === 0);
            });

        this.incidentCoverageLoaded = true;
    },
    markIncidentCoverageUnavailable() {
        document
            .querySelectorAll(
                "[data-incident-count-branch], [data-incident-count-service-area], [data-incident-count-group]",
            )
            .forEach((element) => {
                element.textContent = "—";
                element.title = "Data incident tidak tersedia";
            });
    },
    toggleIncidentCountMuted(element, muted) {
        const cell = element.closest("[data-incident-count-cell]") || element;
        cell.classList.toggle("text-ink-300", muted);
        cell.classList.toggle("dark:text-ink-600", muted);
        cell.classList.toggle("text-amber-800", !muted);
        cell.classList.toggle("dark:text-amber-200", !muted);
    },
    selectTab(tab) {
        this.dashboardTab = tab;
        const url = new URL(window.location.href);
        url.searchParams.set("tab", tab);
        window.history.replaceState({}, "", url);
        if (tab === "summary") {
            this.loadMonitoringSummary();
        } else if (tab === "aiss") {
            this.loadAissSummary();
        }
    },
    async loadAissSummary() {
        if (
            this.aissSummaryLoaded ||
            this.aissSummaryLoading ||
            !this.aissSummaryEndpoint
        ) {
            return;
        }

        this.aissSummaryLoading = true;
        this.aissSummaryError = "";
        try {
            const url = new URL(this.aissSummaryEndpoint, window.location.origin);
            Object.entries(this.monitoringFilters || {}).forEach(([key, value]) => {
                if (value !== "" && value !== null && value !== undefined) {
                    url.searchParams.set(key, value);
                }
            });
            url.searchParams.set("budget_type", this.aissBudgetType);
            const response = await fetch(url, {
                headers: {
                    Accept: "text/html",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });
            if (!response.ok) {
                throw new Error("Ringkasan Status AISS gagal dimuat.");
            }

            this.aissSummaryHtml = await response.text();
            this.aissSummaryLoaded = true;
        } catch (error) {
            this.aissSummaryError = error?.message || "Ringkasan Status AISS gagal dimuat.";
        } finally {
            this.aissSummaryLoading = false;
        }
    },
    changeAissBudgetType() {
        this.aissSummaryLoaded = false;
        this.aissSummaryHtml = "";
        this.loadAissSummary();
    },
    aissLopUrl(endpoint, page = null) {
        const url = new URL(endpoint, window.location.origin);
        Object.entries(this.monitoringFilters || {}).forEach(([key, value]) => {
            if (value !== "" && value !== null && value !== undefined) {
                url.searchParams.set(key, value);
            }
        });
        url.searchParams.set("budget_type", this.aissBudgetType);
        url.searchParams.set("aiss_status", this.aissLopCriteria.status);
        if (this.aissLopCriteria.month) {
            url.searchParams.set("drilldown_month", this.aissLopCriteria.month);
        }
        if (this.aissLopCriteria.branchKey) {
            url.searchParams.set("branch_key", this.aissLopCriteria.branchKey);
        }
        if (page !== null) url.searchParams.set("page", String(page));

        return url;
    },
    async openAissLopModal(status, month = "", branchKey = "", branchLabel = "") {
        this.aissLopCriteria = { status, month, branchKey, branchLabel };
        const statusLabel = status === "__ALL__" ? "Semua Status AISS" : status;
        const monthLabel = month
            ? new Date(`${month}-01T00:00:00`).toLocaleDateString("id-ID", { month: "long", year: "numeric" })
            : "September–Desember";
        this.aissLopModalTitle = [statusLabel, branchLabel, monthLabel].filter(Boolean).join(" · ");
        this.aissLopModalOpen = true;
        await this.loadAissLopsPage(1);
    },
    async loadAissLopsPage(page) {
        if (!this.aissLopEndpoint) return;

        this.aissLopLoading = true;
        this.aissLopError = "";
        try {
            const response = await fetch(this.aissLopUrl(this.aissLopEndpoint, page), {
                credentials: "same-origin",
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(data.message || "Daftar LOP gagal dimuat.");

            this.aissLopRows = data.data || [];
            this.aissLopPage = Number(data.current_page || 1);
            this.aissLopLastPage = Number(data.last_page || 1);
            this.aissLopTotal = Number(data.total || 0);
        } catch (error) {
            this.aissLopError = error?.message || "Daftar LOP gagal dimuat.";
        } finally {
            this.aissLopLoading = false;
        }
    },
    aissLopExportUrl() {
        return this.aissLopUrl(this.aissLopExportEndpoint).toString();
    },
    async startManualAissSync() {
        if (this.aissSyncSubmitting || this.aissSyncPolling || !this.aissSyncEndpoint) return;

        this.aissSyncSubmitting = true;
        this.aissSyncMessage = "Meminta sinkronisasi...";
        try {
            const response = await fetch(this.aissSyncEndpoint, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')?.content ?? "",
                },
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(data.message || "Sinkronisasi Status AISS gagal dimulai.");
            }

            this.aissSyncMessage = "Sinkronisasi masuk antrean...";
            await this.pollManualAissSync(data.status_url);
        } catch (error) {
            this.aissSyncMessage = error?.message || "Sinkronisasi Status AISS gagal dimulai.";
        } finally {
            this.aissSyncSubmitting = false;
            this.aissSyncPolling = false;
        }
    },
    async pollManualAissSync(statusUrl) {
        if (!statusUrl) throw new Error("URL status batch sinkronisasi tidak tersedia.");

        this.aissSyncPolling = true;
        for (let attempt = 0; attempt < 210; attempt++) {
            await new Promise((resolve) => window.setTimeout(resolve, 3000));
            const response = await fetch(statusUrl, {
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(data.message || "Status sinkronisasi tidak dapat diperiksa.");
            }

            if (["completed", "partial", "failed"].includes(data.status)) {
                const summary = `${Number(data.success_rows || 0).toLocaleString("id-ID")} berhasil, ${Number(data.skipped_rows || 0).toLocaleString("id-ID")} dilewati, ${Number(data.failed_rows || 0).toLocaleString("id-ID")} gagal.`;
                this.aissSyncMessage = data.status === "failed"
                    ? data.error_message || `Sinkronisasi gagal. ${summary}`
                    : `Sinkronisasi ${data.status === "partial" ? "selesai sebagian" : "selesai"}. ${summary}`;
                this.aissSummaryLoaded = false;
                this.aissSummaryHtml = "";
                await this.loadAissSummary();

                return;
            }

            const total = Number(data.total_rows || 0);
            const processed = Number(data.processed_rows || 0);
            this.aissSyncMessage = total > 0
                ? `Sinkronisasi berjalan: ${processed.toLocaleString("id-ID")} / ${total.toLocaleString("id-ID")} baris...`
                : "Sinkronisasi berjalan...";
        }

        this.aissSyncMessage = "Sinkronisasi masih berjalan. Periksa History Import AISS untuk status terbaru.";
    },
    async loadMonitoringSummary() {
        if (
            this.monitoringSummaryLoaded ||
            this.monitoringSummaryLoading ||
            !this.monitoringSummaryEndpoint
        ) {
            return;
        }

        this.monitoringSummaryLoading = true;
        this.monitoringSummaryError = "";
        try {
            const url = new URL(
                this.monitoringSummaryEndpoint,
                window.location.origin,
            );
            Object.entries(this.monitoringFilters || {}).forEach(
                ([key, value]) => {
                    if (value !== "" && value !== null && value !== undefined) {
                        url.searchParams.set(key, value);
                    }
                },
            );
            if (this.monitoringDate) {
                url.searchParams.set("date", this.monitoringDate);
            }

            const response = await fetch(url, {
                headers: {
                    Accept: "text/html",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });
            if (!response.ok) {
                throw new Error("Ringkasan aktivitas gagal dimuat.");
            }

            this.monitoringSummaryHtml = await response.text();
            this.monitoringSummaryLoaded = true;
        } catch (error) {
            this.monitoringSummaryError =
                error?.message || "Ringkasan aktivitas gagal dimuat.";
        } finally {
            this.monitoringSummaryLoading = false;
        }
    },
    nextTab(direction) {
        const tabs = ["status", "aiss", "summary"];
        const tab =
            tabs[
                (tabs.indexOf(this.dashboardTab) + direction + tabs.length) %
                    tabs.length
            ];
        this.selectTab(tab);
        document.getElementById("dashboard-tab-" + tab)?.focus();
    },
    endpoint,
    title: "Daftar LOP",
    subtitle: "",
    loading: false,
    error: "",
    rows: [],
    total: 0,

    async open(title, filters = {}) {
        this.title = title;
        this.subtitle = "Memuat data sesuai angka pada matrix";
        this.loading = true;
        this.error = "";
        this.rows = [];
        this.total = 0;
        this.$refs.matrixModal.showModal();

        const url = new URL(this.endpoint, window.location.origin);
        Object.entries(filters).forEach(([key, value]) => {
            if (value !== "" && value != null) url.searchParams.set(key, value);
        });

        try {
            const response = await fetch(url, {
                headers: { Accept: "application/json" },
            });
            if (!response.ok)
                throw new Error(`Gagal memuat data (${response.status})`);
            const data = await response.json();
            this.rows = data.data || [];
            this.total = Number(data.total || 0);
            this.subtitle = `${this.total.toLocaleString("id-ID")} LOP ditemukan`;
        } catch (error) {
            this.error = error?.message || "Daftar LOP tidak dapat dimuat.";
        } finally {
            this.loading = false;
        }
    },

    close() {
        this.$refs.matrixModal.close();
    },
});

window.monitoringAutoRefresh = (endpoint, initialRevision, initialUpdatedAt) => ({
    monitoringRefreshEndpoint: endpoint,
    monitoringRevision: initialRevision,
    monitoringUpdatedAt: initialUpdatedAt,
    monitoringRefreshing: false,
    monitoringRefreshMessage: "",
    monitoringRefreshTimer: null,
    monitoringVisibilityHandler: null,
    monitoringRefreshController: null,
    monitoringRetryAfter: 0,
    monitoringFailureCount: 0,

    init() {
        this.setMonitoringRefreshMessage();
        this.monitoringRefreshTimer = window.setInterval(() => {
            if (!document.hidden) this.refreshMonitoring();
        }, 30000);
        this.monitoringVisibilityHandler = () => {
            if (!document.hidden) this.refreshMonitoring();
        };
        document.addEventListener("visibilitychange", this.monitoringVisibilityHandler);
    },

    destroy() {
        window.clearInterval(this.monitoringRefreshTimer);
        document.removeEventListener("visibilitychange", this.monitoringVisibilityHandler);
        this.monitoringRefreshController?.abort();
    },

    setMonitoringRefreshMessage(message = "") {
        if (message) {
            this.monitoringRefreshMessage = message;
            return;
        }
        const time = this.monitoringUpdatedAt
            ? new Intl.DateTimeFormat("id-ID", {
                  hour: "2-digit", minute: "2-digit", second: "2-digit",
                  timeZone: "Asia/Jakarta",
              }).format(new Date(this.monitoringUpdatedAt))
            : "belum tersedia";
        this.monitoringRefreshMessage = `Pembaruan otomatis setiap 30 detik · terakhir diperbarui ${time} WIB`;
    },

    setMonitoringDownloadDisabled(disabled) {
        const disabledButton = this.$root.querySelector("[data-ticket-download-disabled]");
        const downloadOptions = this.$root.querySelector("[data-ticket-download-options]");
        if (!disabledButton || !downloadOptions) return;

        disabledButton.hidden = !disabled;
        downloadOptions.hidden = disabled;
        if (disabled) downloadOptions.open = false;
    },

    async refreshMonitoring(manual = false) {
        if (this.monitoringRefreshing || document.hidden) return;
        if (!manual && Date.now() < this.monitoringRetryAfter) return;
        const liveContent = this.$refs.monitoringLiveContent;
        if (!liveContent || liveContent.querySelector("dialog[open]")) return;
        const focused = document.activeElement;
        if (!manual && focused && liveContent.contains(focused)
            && focused.matches("input, select, textarea, button, a[href], [tabindex]:not([tabindex='-1'])")) return;

        this.monitoringRefreshing = true;
        const controller = new AbortController();
        this.monitoringRefreshController = controller;
        const timeout = window.setTimeout(() => controller.abort(), 25000);
        try {
            const url = new URL(this.monitoringRefreshEndpoint, window.location.origin);
            url.search = window.location.search;
            const response = await fetch(url, {
                credentials: "same-origin",
                cache: "no-store",
                signal: controller.signal,
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            if (!response.ok) throw new Error(`Refresh gagal (${response.status}).`);
            const data = await response.json();
            this.setMonitoringDownloadDisabled(data.sourceUnavailable || data.sourceLoading);
            if (data.sourceLoading) {
                const progress = data.sourceProgress || {};
                const completed = Number(progress.completed_chunks || 0);
                const total = Number(progress.total_chunks || 0);
                this.setMonitoringRefreshMessage(total > 0
                    ? `Menyiapkan data tiket · ${completed.toLocaleString("id-ID")} dari ${total.toLocaleString("id-ID")} bagian selesai.`
                    : completed > 0
                        ? `Menyiapkan data tiket · ${completed.toLocaleString("id-ID")} bagian selesai.`
                        : "Menyiapkan data tiket di antrean…");
                return;
            }
            if (data.sourceRefreshing) {
                this.setMonitoringRefreshMessage("Memperbarui ringkasan tiket di antrean; data terakhir tetap ditampilkan.");
                return;
            }
            if (data.sourceUnavailable) {
                // During the first async load there is no previous good content
                // to preserve. Replace the loading shell with the server's
                // unavailable state so a failed queue/source job is visible.
                if (liveContent.querySelector("[data-monitoring-source-loading]")
                    && data.revision !== this.monitoringRevision) {
                    liveContent.innerHTML = data.html;
                    this.monitoringRevision = data.revision;
                    liveContent.dataset.monitoringRevision = data.revision;
                }
                this.monitoringFailureCount += 1;
                this.monitoringRetryAfter = Date.now() + Math.min(120000, 30000 * this.monitoringFailureCount);
                this.setMonitoringRefreshMessage("Sumber tiket belum tersedia; data terakhir tetap ditampilkan.");
                return;
            }
            if (data.revision !== this.monitoringRevision) {
                const groups = liveContent.querySelector('[data-monitoring-groups="ticket-groups"]');
                const currentState = groups && window.Alpine?.$data(groups)?.openGroups;
                const groupState = currentState ? { ...currentState } : null;
                liveContent.innerHTML = data.html;
                await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                const refreshedGroups = liveContent.querySelector('[data-monitoring-groups="ticket-groups"]');
                const refreshedState = refreshedGroups && window.Alpine?.$data(refreshedGroups);
                if (groupState && refreshedState) {
                    refreshedState.openGroups = Object.fromEntries(
                        Object.keys(refreshedState.openGroups).map((key) => [key, groupState[key] ?? refreshedState.openGroups[key]]),
                    );
                }
                this.monitoringRevision = data.revision;
                liveContent.dataset.monitoringRevision = data.revision;
            }
            this.monitoringUpdatedAt = data.updatedAt;
            this.monitoringFailureCount = 0;
            this.monitoringRetryAfter = 0;
            this.setMonitoringRefreshMessage();
        } catch {
            this.monitoringFailureCount += 1;
            this.monitoringRetryAfter = Date.now() + Math.min(120000, 30000 * this.monitoringFailureCount);
            this.setMonitoringRefreshMessage(manual
                ? "Pembaruan gagal. Data terakhir tetap ditampilkan."
                : "Koneksi refresh bermasalah; data terakhir tetap ditampilkan.");
        } finally {
            window.clearTimeout(timeout);
            this.monitoringRefreshController = null;
            this.monitoringRefreshing = false;
        }
    },
});

window.ticketMonitoringModal = (endpoint) => ({
    endpoint,
    title: "Detail tiket",
    url: "",
    loading: false,
    error: "",
    html: "",
    async openDetail(event) {
        const trigger = event.currentTarget;
        const url = trigger?.dataset?.monitoringDetail;
        if (!url) {
            return;
        }

        this.title = trigger.dataset.monitoringTitle || "Detail tiket";
        this.url = url;
        this.html = "";
        this.error = "";
        this.loading = true;
        if (!this.$refs.detailDialog?.open) {
            this.$refs.detailDialog?.showModal();
        }
        await this.load(url);
    },

    openDetailFromUrl() {
        if (this.url !== "") {
            this.error = "";
            this.loading = true;
            this.load(this.url);
        }
    },

    async handleDetailClick(event) {
        const link = event.target.closest(
            "[data-monitoring-pagination] a[href]",
        );
        if (!link) {
            return;
        }
        event.preventDefault();
        this.url = link.href;
        this.error = "";
        this.loading = true;
        this.$refs.detailBody?.scrollTo({ top: 0 });
        await this.load(link.href);
    },

    async load(url) {
        try {
            const response = await fetch(url, {
                headers: {
                    Accept: "text/html",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });
            if (!response.ok) {
                throw new Error(
                    `Gagal memuat detail tiket (${response.status}).`,
                );
            }
            this.html = await response.text();
        } catch (error) {
            this.error =
                error?.message || "Detail tiket tidak dapat dimuat.";
        } finally {
            this.loading = false;
        }
    },

    closeDetail() {
        this.$refs.detailDialog?.close();
    },
});

window.Alpine = Alpine;

const lazyModalRequests = new Map();
function showUiNotice(message) {
    const notice = document.createElement("div");
    notice.className = "fixed right-4 top-4 z-[10000] flex w-[calc(100%-2rem)] max-w-sm items-start justify-between gap-3 rounded-xl border border-red-200 bg-white p-4 text-sm text-red-800 shadow-xl dark:border-red-900 dark:bg-ink-900 dark:text-red-200";
    notice.setAttribute("role", "alert");
    notice.setAttribute("aria-live", "assertive");
    const text = document.createElement("p");
    text.className = "font-semibold";
    text.textContent = message;
    const close = document.createElement("button");
    close.type = "button";
    close.className = "shrink-0 rounded-md px-2 py-1 text-xs font-bold hover:bg-red-50 dark:hover:bg-red-950/40";
    close.setAttribute("aria-label", "Tutup pemberitahuan");
    close.textContent = "Tutup";
    close.addEventListener("click", () => notice.remove(), { once: true });
    notice.append(text, close);
    document.body.append(notice);
    window.setTimeout(() => notice.remove(), 6000);
}

document.addEventListener("submit", (event) => {
    const submitter = event.submitter;
    const label = submitter?.querySelector("[data-submit-label]");
    if (!label || submitter.disabled) return;

    queueMicrotask(() => {
        if (event.defaultPrevented) return;
        label.textContent = submitter.dataset.loadingLabel || "Memproses…";
        submitter.querySelector("[data-submit-spinner]")?.classList.remove("hidden");
        submitter.disabled = true;
        submitter.setAttribute("aria-busy", "true");
    });
});

document.addEventListener("click", async (event) => {
    const trigger = event.target.closest("[data-lazy-modal-url][data-lazy-modal-target]");
    if (!trigger) return;

    event.preventDefault();
    const targetId = trigger.dataset.lazyModalTarget;
    let dialog = document.getElementById(targetId);

    if (!dialog) {
        let request = lazyModalRequests.get(targetId);
        if (!request) {
            trigger.setAttribute("aria-busy", "true");
            const loadingDialog = document.createElement("dialog");
            loadingDialog.className = "fixed inset-0 m-auto rounded-2xl border border-ink-100 bg-white p-0 shadow-2xl backdrop:bg-ink-950/50 dark:border-ink-700 dark:bg-ink-900";
            loadingDialog.setAttribute("aria-label", "Memuat detail LOP");
            loadingDialog.innerHTML = '<div role="status" class="flex items-center gap-3 px-6 py-5 text-sm font-semibold text-ink-700 dark:text-ink-200"><span class="h-5 w-5 animate-spin text-brand-600" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" class="h-full w-full"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg></span>Memuat informasi…</div>';
            document.body.append(loadingDialog);
            loadingDialog.showModal();
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 25000);
            request = fetch(trigger.dataset.lazyModalUrl, {
                credentials: "same-origin",
                signal: controller.signal,
                headers: { Accept: "text/html", "X-Requested-With": "XMLHttpRequest" },
            }).then(async (response) => {
                if (!response.ok) {
                    throw new Error(response.status === 403
                        ? "Anda tidak memiliki akses untuk membuka tindakan ini."
                        : "Detail belum berhasil dimuat. Coba lagi.");
                }
                const template = document.createElement("template");
                template.innerHTML = await response.text();
                const modal = template.content.querySelector("dialog");
                if (!modal || modal.id !== targetId) {
                    throw new Error("Tampilan detail tidak dapat dibuka.");
                }
                document.body.append(template.content);
                dialog = document.getElementById(targetId);
                Alpine.initTree(dialog);
                return dialog;
            }).catch((error) => {
                lazyModalRequests.delete(targetId);
                showUiNotice(error.name === "AbortError"
                    ? "Memuat informasi terlalu lama. Silakan coba kembali."
                    : error.message || "Detail belum berhasil dimuat. Coba lagi.");
                return null;
            }).finally(() => {
                window.clearTimeout(timeout);
                trigger.removeAttribute("aria-busy");
                loadingDialog.close();
                loadingDialog.remove();
            });
            lazyModalRequests.set(targetId, request);
        }
        dialog = await request;
    }

    if (dialog && !dialog.open) dialog.showModal();
});

Alpine.start();
