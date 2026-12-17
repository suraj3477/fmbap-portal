<script setup>
import { ref, computed, watch } from 'vue';
import { usePage, Head, Link, useForm, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import AmountInWords from '@/Components/AmountInWords.vue';

const props = defineProps({
    schemes: { type: Array, default: () => [] },
    statePlanSummaries: { type: Array, default: () => [] },
    initialState: { type: String, default: 'ALL' },
    initialSearch: { type: String, default: '' },
    stats: {
        type: Object,
        default: () => ({
            total: 0, completed: 0, ongoing: 0,
            total_sanctioned: '0.00', total_released: '0.00', total_state_released: '0.00',
            total_executed: '0.00', total_curtailed: '0.00', avg_progress: 0,
        }),
    },
});

const page = usePage();
const user = computed(() => page.props.auth?.user);
const canSubmitDpr = computed(() =>
    ['super_admin', 'board_official', 'state_official'].includes(user.value?.role)
);

// ─── Search, Filter, Sort & Pagination ───
const search = ref(props.initialSearch || '');
const selectedState = ref(props.initialState || 'ALL');
const selectedBasin = ref('ALL');
const selectedPlan = ref('ALL');
const selectedFY = ref('ALL');
const statusFilter = ref('ALL');   // ALL | ONGOING | COMPLETED
const sortBy = ref('ONGOING_FIRST'); // ONGOING_FIRST | PROGRESS_DESC | SANCTIONED_DESC | NEWEST
const expandedSchemeId = ref(null);
const currentPage = ref(1);
const perPage = 15;

// Helper to determine financial year
const getSchemeFY = (s) => {
    if (s.metadata?.financial_year) return s.metadata.financial_year;
    if (s.financial_year) return s.financial_year;
    const dateStr = s.created_at || s.submitted_at;
    if (!dateStr) return '2026-2027';
    try {
        const d = new Date(dateStr);
        const y = d.getFullYear();
        const m = d.getMonth() + 1; // 1-12
        if (m >= 4) {
            return `${y}-${y + 1}`;
        } else {
            return `${y - 1}-${y}`;
        }
    } catch {
        return '2026-2027';
    }
};

// Helper to determine if a scheme is ongoing
const isSchemeOngoing = (s) => {
    return s.physical_status !== 'Completed' && Number(s.physical_progress_pct) < 100;
};

// Helper to determine if scheme has submissions pending at BB
const isSchemePendingBB = (s) => {
    const hasPendingPr = Array.isArray(s.payment_requests) && s.payment_requests.some(pr => 
        ['SUBMITTED_TO_BB', 'BB_MONITORING_PENDING'].includes(pr.status)
    );
    const hasPendingProg = Array.isArray(s.progress_reports) && s.progress_reports.some(pr => 
        pr.status === 'SUBMITTED'
    );
    return Boolean(hasPendingPr || hasPendingProg);
};

// Helper to determine if scheme has submissions pending at MoJS
const isSchemePendingMoJS = (s) => {
    const hasPendingPr = Array.isArray(s.payment_requests) && s.payment_requests.some(pr => 
        pr.status === 'FORWARDED_TO_MOJS'
    );
    const hasPendingProposal = s.fmbap_project && s.fmbap_project.status === 'FORWARDED_TO_MOJS';
    return Boolean(hasPendingPr || hasPendingProposal);
};

// ─── Computed counts (client-side) ───
const completedCount = computed(() =>
    props.schemes.filter(s => s.physical_status === 'Completed' || Number(s.physical_progress_pct) >= 100).length
);
const ongoingCount = computed(() =>
    props.schemes.filter(s => isSchemeOngoing(s)).length
);
const pendingBBCount = computed(() =>
    props.schemes.filter(s => isSchemePendingBB(s)).length
);
const pendingMoJSCount = computed(() =>
    props.schemes.filter(s => isSchemePendingMoJS(s)).length
);
const totalCount = computed(() => props.schemes.length);

const totalSanctionedCr = computed(() => {
    const sum = props.schemes.reduce((acc, s) => acc + (parseFloat(s.sanctioned_amount_cr) || 0), 0);
    return sum.toFixed(2);
});

const totalReleasedCr = computed(() => {
    const sum = props.schemes.reduce((acc, s) => acc + (parseFloat(s.released_central_share_cr) || 0), 0);
    return sum.toFixed(2);
});

const totalStateReleasedCr = computed(() => {
    const sum = props.schemes.reduce((acc, s) => acc + (parseFloat(s.released_state_share_cr) || 0), 0);
    return sum.toFixed(2);
});

const totalExecutedCr = computed(() => {
    const sum = props.schemes.reduce((acc, s) => acc + (parseFloat(s.executed_amount_cr) || 0), 0);
    return sum.toFixed(2);
});

const totalCurtailedCr = computed(() => {
    const sum = props.schemes.reduce((acc, s) => acc + (parseFloat(s.curtailed_amount_cr) || 0), 0);
    return sum.toFixed(2);
});

const avgPhysicalProgress = computed(() => {
    if (props.schemes.length === 0) return 0;
    const sum = props.schemes.reduce((acc, s) => acc + (parseFloat(s.physical_progress_pct) || 0), 0);
    return Math.round(sum / props.schemes.length);
});

const availableStates = computed(() => {
    const set = new Set([
        ...props.schemes.map(s => s.state).filter(Boolean),
        ...(props.statePlanSummaries || []).map(s => s.state).filter(Boolean),
    ]);
    return ['ALL', ...Array.from(set).sort()];
});

const stateQuickCards = computed(() => {
    const list = props.statePlanSummaries || [];
    if (list.length > 0) {
        return list.map(summary => {
            const stSchemes = props.schemes.filter(s => s.state === summary.state);
            const sanctionedCr = stSchemes.reduce((acc, s) => acc + (parseFloat(s.sanctioned_amount_cr) || 0), 0);
            const csReleasedCr = stSchemes.reduce((acc, s) => acc + (parseFloat(s.released_central_share_cr) || 0), 0);
            const ssReleasedCr = stSchemes.reduce((acc, s) => acc + (parseFloat(s.released_state_share_cr) || 0), 0);
            return {
                state: summary.state,
                count: stSchemes.length,
                sanctionedCr: sanctionedCr.toFixed(2),
                csReleasedCr: stSchemes.length > 0 ? csReleasedCr.toFixed(2) : parseFloat(summary.total_released_cr || 0).toFixed(2),
                ssReleasedCr: ssReleasedCr.toFixed(2),
                abstractReleasedCr: parseFloat(summary.total_released_cr || 0).toFixed(2),
                hasAbstractOnly: stSchemes.length === 0,
            };
        });
    }
    return availableStates.value
        .filter(s => s !== 'ALL')
        .map(st => {
            const stSchemes = props.schemes.filter(s => s.state === st);
            return {
                state: st,
                count: stSchemes.length,
                sanctionedCr: stSchemes.reduce((acc, s) => acc + (parseFloat(s.sanctioned_amount_cr) || 0), 0).toFixed(2),
                csReleasedCr: stSchemes.reduce((acc, s) => acc + (parseFloat(s.released_central_share_cr) || 0), 0).toFixed(2),
                ssReleasedCr: stSchemes.reduce((acc, s) => acc + (parseFloat(s.released_state_share_cr) || 0), 0).toFixed(2),
                abstractReleasedCr: '0.00',
                hasAbstractOnly: stSchemes.length === 0,
            };
        });
});

const selectedStateAbstract = computed(() => {
    const target = user.value?.role === 'state_official' ? (user.value?.state || selectedState.value) : selectedState.value;
    if (!target || target === 'ALL') return null;
    return (props.statePlanSummaries || []).find(s => s.state === target) || null;
});

const availablePlans = computed(() => {
    const set = new Set(props.schemes.map(s => s.plan_period).filter(Boolean));
    return ['ALL', ...Array.from(set)];
});

const availableBasins = computed(() => {
    const set = new Set(props.schemes.map(s => s.river_basin).filter(Boolean));
    return ['ALL', ...Array.from(set)];
});

const availableFYs = computed(() => {
    const fromData = props.schemes.map(s => getSchemeFY(s)).filter(Boolean);
    const defaults = ['2026-2027', '2025-2026', '2024-2025', '2023-2024', '2022-2023'];
    const set = new Set([...fromData, ...defaults]);
    const sorted = Array.from(set).sort().reverse();
    return ['ALL', ...sorted];
});

// Sorted schemes
const sortedSchemes = computed(() => {
    return [...props.schemes].sort((a, b) => {
        if (sortBy.value === 'ONGOING_FIRST') {
            const aOngoing = isSchemeOngoing(a) ? 1 : 0;
            const bOngoing = isSchemeOngoing(b) ? 1 : 0;
            if (aOngoing !== bOngoing) {
                return bOngoing - aOngoing;
            }
            return (b.id || 0) - (a.id || 0);
        }
        if (sortBy.value === 'PROGRESS_DESC') {
            return (Number(b.physical_progress_pct) || 0) - (Number(a.physical_progress_pct) || 0);
        }
        if (sortBy.value === 'SANCTIONED_DESC') {
            return (Number(b.sanctioned_amount_cr) || 0) - (Number(a.sanctioned_amount_cr) || 0);
        }
        if (sortBy.value === 'NEWEST') {
            return (b.id || 0) - (a.id || 0);
        }
        return (b.id || 0) - (a.id || 0);
    });
});

const filteredSchemes = computed(() => {
    const q = search.value.trim().toLowerCase();
    return sortedSchemes.value.filter(s => {
        const matchQ = !q ||
            s.scheme_code?.toLowerCase().includes(q) ||
            s.scheme_name?.toLowerCase().includes(q) ||
            s.district?.toLowerCase().includes(q) ||
            s.division?.toLowerCase().includes(q) ||
            s.state?.toLowerCase().includes(q) ||
            s.river_basin?.toLowerCase().includes(q);
        if (!matchQ) return false;

        if (selectedState.value !== 'ALL' && s.state !== selectedState.value) {
            return false;
        }

        if (selectedPlan.value !== 'ALL' && s.plan_period !== selectedPlan.value) {
            return false;
        }

        if (selectedFY.value !== 'ALL' && getSchemeFY(s) !== selectedFY.value) {
            return false;
        }

        if (statusFilter.value === 'PENDING_BB')
            return isSchemePendingBB(s);
        if (statusFilter.value === 'PENDING_MOJS')
            return isSchemePendingMoJS(s);
        if (statusFilter.value === 'COMPLETED')
            return s.physical_status === 'Completed' || Number(s.physical_progress_pct) >= 100;
        if (statusFilter.value === 'ONGOING')
            return isSchemeOngoing(s);
        return true;
    });
});

const totalPages = computed(() => Math.max(1, Math.ceil(filteredSchemes.value.length / perPage)));
const paginatedSchemes = computed(() => {
    const start = (currentPage.value - 1) * perPage;
    return filteredSchemes.value.slice(start, start + perPage);
});

watch([search, selectedState, selectedPlan, selectedFY, statusFilter, sortBy], () => {
    currentPage.value = 1;
});

const goToPage = n => {
    if (n >= 1 && n <= totalPages.value) {
        currentPage.value = n;
        window.scrollTo({ top: 300, behavior: 'smooth' });
    }
};

const toggleExpand = id => {
    expandedSchemeId.value = expandedSchemeId.value === id ? null : id;
};

// ─── Date Helpers ───
const formatDate = (dateStr) => {
    if (!dateStr) return '—';
    try {
        const d = new Date(dateStr);
        if (isNaN(d.getTime())) return dateStr;
        return d.toLocaleDateString('en-IN', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
        });
    } catch (e) {
        return dateStr;
    }
};

// ─── Helpers for Format ───
const fmtCr = (val) => {
    const n = parseFloat(val);
    return isNaN(n) ? '0.00' : n.toFixed(2);
};
const fmtLakh = (crVal, explicitLakh = null) => {
    if (explicitLakh !== null && explicitLakh !== undefined && !isNaN(parseFloat(explicitLakh))) {
        return parseFloat(explicitLakh).toFixed(2);
    }
    const n = parseFloat(crVal);
    return isNaN(n) ? '0.00' : (n * 100).toFixed(2);
};

// ─── Export CSV ───
const exportCSV = () => {
    const headers = [
        'Scheme Code',
        'Plan Period',
        'Project Name',
        'Division Name',
        'State',
        'River Basin',
        'S. Cost (Cr)',
        'Physical Progress %',
        'Executed Amount (Cr)',
        'Funding Ratio',
        'Central Share (Cr)',
        'State Share (Cr)',
        'C.S. Released (Cr)',
        'S. Share Released (Cr)',
        'C.S. Balance (Cr)',
        'State Share Balance (Cr)',
        'Funding Proposal Amount (Cr)',
        'BB Recommended Amount (Cr)',
        'BB Recommended Date',
        'Physical Status',
        'Last Updated'
    ];
    const rows = filteredSchemes.value.map(s => [
        `"${s.scheme_code || ''}"`,
        `"${s.plan_period || ''}"`,
        `"${(s.scheme_name || '').replace(/"/g, '""')}"`,
        `"${(s.division || s.district || '').replace(/"/g, '""')}"`,
        `"${s.state || ''}"`,
        `"${s.river_basin || ''}"`,
        `"${fmtCr(s.sanctioned_amount_cr)}"`,
        `"${s.physical_progress_pct || 0}"`,
        `"${fmtCr(s.executed_amount_cr)}"`,
        `"${s.funding_ratio || ((s.central_share_pct || 90) + ':' + (s.state_share_pct || 10))}"`,
        `"${fmtCr(s.central_share_entitlement_cr ?? s.central_share_cr)}"`,
        `"${fmtCr(s.state_share_entitlement_cr ?? s.state_share_cr)}"`,
        `"${fmtCr(s.released_central_share_cr)}"`,
        `"${fmtCr(s.released_state_share_cr ?? s.state_share_released_cr)}"`,
        `"${fmtCr(s.balance_central_share_cr)}"`,
        `"${fmtCr(s.balance_state_share_cr)}"`,
        `"${fmtCr(s.funding_proposal_amount_cr)}"`,
        `"${s.bb_recommended_amount_cr !== null && s.bb_recommended_amount_cr !== undefined ? fmtCr(s.bb_recommended_amount_cr) : ''}"`,
        `"${s.bb_recommended_date_label || s.bb_recommended_date || ''}"`,
        `"${s.physical_status || 'Ongoing'}"`,
        `"${formatDate(s.updated_at || s.created_at)}"`
    ]);
    const csvContent = 'data:text/csv;charset=utf-8,' + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement('a');
    link.setAttribute('href', encodedUri);
    link.setAttribute('download', `FMBAP_Scheme_Master_Catalogue_${new Date().toISOString().slice(0, 10)}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
};

// Modal State: Excel Ingestion & Manual Entry
const isModalOpen = ref(false);
const modalMode = ref('manual'); // 'excel' | 'manual' - default to manual entry
const excelFile = ref(null);
const isParsing = ref(false);
const parseError = ref('');
const parsedRows = ref([]);
const isImporting = ref(false);
const isFetchingCode = ref(false);

const manualForm = useForm({
    scheme_code: '',
    scheme_name: '',
    division: '',
    district: '',
    plan_period: 'Beyond XII Plan',
    estimated_cost_lakh: '',
    sanctioned_amount_cr: '',
    executed_amount_cr: '',
    central_share_pct: 90,
    state_share_pct: 10,
    fund_utilised_cs_lakh: '',
    fund_utilised_ss_lakh: '',
    state: user.value?.state || 'Assam',
    river_basin: 'Brahmaputra',
    physical_status: 'Ongoing',
    physical_progress_pct: 0,
});

watch(() => manualForm.central_share_pct, (val) => {
    const num = Math.max(0, Math.min(100, parseInt(val || 0, 10)));
    manualForm.state_share_pct = 100 - num;
});

watch(() => manualForm.estimated_cost_lakh, (val) => {
    if (val && !isNaN(val)) {
        manualForm.sanctioned_amount_cr = (parseFloat(val) / 100).toFixed(2);
    }
});

const fetchNextCode = async () => {
    try {
        isFetchingCode.value = true;
        const res = await window.axios.get(route('schemes.next-code'), {
            params: { state: manualForm.state || user.value?.state || 'Assam' }
        });
        if (res.data?.next_code) {
            manualForm.scheme_code = res.data.next_code;
            manualForm.clearErrors('scheme_code');
        }
    } catch (e) {
        console.error('Failed to get next scheme code', e);
    } finally {
        isFetchingCode.value = false;
    }
};

const openAddModal = (mode = 'manual') => {
    modalMode.value = mode;
    isModalOpen.value = true;
    manualForm.clearErrors();
    if (user.value?.role === 'state_official' && user.value?.state) {
        manualForm.state = user.value.state;
    }
    if (mode === 'manual' && !manualForm.scheme_code) {
        fetchNextCode();
    }
};

watch(modalMode, (mode) => {
    if (mode === 'manual' && !manualForm.scheme_code) {
        fetchNextCode();
    }
});

const onFileSelected = async (e) => {
    const file = e.target.files?.[0] || e.dataTransfer?.files?.[0];
    if (!file) return;
    excelFile.value = file;
    parseError.value = '';
    isParsing.value = true;
    parsedRows.value = [];

    const formData = new FormData();
    formData.append('excel_file', file);

    try {
        const res = await window.axios.post(route('schemes.parse-excel'), formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        if (res.data?.rows) {
            parsedRows.value = res.data.rows;
        }
    } catch (err) {
        parseError.value = err.response?.data?.error || err.message || 'Failed to parse Excel file.';
    } finally {
        isParsing.value = false;
    }
};

const commitImport = () => {
    if (!parsedRows.value.length) return;
    isImporting.value = true;
    router.post(route('schemes.import-excel'), { rows: parsedRows.value }, {
        onSuccess: () => {
            isModalOpen.value = false;
            parsedRows.value = [];
            excelFile.value = null;
            isImporting.value = false;
        },
        onError: () => {
            isImporting.value = false;
        },
    });
};

const submitManualScheme = () => {
    manualForm.post(route('schemes.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isModalOpen.value = false;
            manualForm.reset();
            manualForm.clearErrors();
        },
    });
};
</script>

<template>
    <Head title="Scheme Master Catalogue — FMBAP" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 py-0.5">
                <div class="flex items-center gap-2.5 min-w-0">
                    <Link
                        :href="route('dashboard')"
                        class="w-8 h-8 rounded-md bg-slate-100 hover:bg-slate-200 flex items-center justify-center text-slate-600 hover:text-slate-900 transition shrink-0"
                        title="Back to Dashboard"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                        </svg>
                    </Link>
                    <div class="min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <h1 class="text-base sm:text-lg font-black text-slate-900 tracking-tight leading-none">
                                Scheme Master Catalogue
                            </h1>
                            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-blue-100 text-[#0F4C9F] border border-blue-200">
                                <span class="w-1.5 h-1.5 rounded-full bg-[#0F4C9F]"></span>
                                Master Register
                            </span>
                        </div>
                        <p class="text-xs text-slate-500 font-medium mt-1 truncate">
                            FMBAP Scheme Baseline &bull; Technical Parameters &bull; Central/State Funding &bull; Execution Progress
                        </p>
                    </div>
                </div>

                <!-- Header Actions (Streamlined Single Row) -->
                <div class="flex items-center gap-2 shrink-0 flex-wrap sm:flex-nowrap">
                    <button
                        v-if="canSubmitDpr"
                        @click="openAddModal('manual')"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-[#0F4C9F] hover:bg-[#0c3c7d] text-white text-xs font-bold rounded-md shadow-xs transition cursor-pointer"
                    >
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4" />
                        </svg>
                        <span>Add Scheme / Import</span>
                    </button>

                    <a
                        :href="route('schemes.download-template')"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1.5 bg-slate-50 hover:bg-slate-100 border border-slate-300 text-slate-700 text-xs font-semibold rounded-md transition"
                        title="Download official FMBAP master spreadsheet template"
                    >
                        <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                        </svg>
                        <span>Template (.xlsx)</span>
                    </a>

                    <button
                        @click="exportCSV"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-300 text-slate-700 text-xs font-semibold rounded-md shadow-2xs transition"
                        title="Export current filtered schemes to CSV"
                    >
                        <svg class="w-3.5 h-3.5 text-emerald-600" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M3 17a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm3.293-7.707a1 1 0 011.414 0L9 10.586V3a1 1 0 112 0v7.586l1.293-1.293a1 1 0 111.414 1.414l-3 3a1 1 0 01-1.414 0l-3-3a1 1 0 010-1.414z" clip-rule="evenodd" />
                        </svg>
                        <span>Export CSV</span>
                    </button>
                </div>
            </div>
        </template>

        <div class="w-full max-w-[1720px] mx-auto px-3 sm:px-6 py-5 space-y-5">

            <!-- ─── 1. EXECUTIVE METRIC CARDS ─── -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3.5">
                <!-- Total Sanctioned Cost -->
                <div class="bg-white p-4.5 rounded-xl border border-slate-200 shadow-2xs flex flex-col justify-between">
                    <div class="flex items-center justify-between text-slate-500 mb-2">
                        <span class="text-xs font-bold uppercase tracking-wider text-slate-600">Total Sanctioned Outlay</span>
                        <span class="p-1.5 bg-blue-50 text-[#0F4C9F] rounded-lg">₹ Cr</span>
                    </div>
                    <div>
                        <div class="text-2xl sm:text-3xl font-black text-slate-900 leading-tight">
                            ₹{{ totalSanctionedCr }} <span class="text-sm font-semibold text-slate-500">Cr</span>
                        </div>
                        <div class="text-[11px] text-slate-500 mt-1 flex items-center justify-between font-medium">
                            <span>Multi-Tier CS:SS Ratios Supported</span>
                            <span class="text-[#0F4C9F] font-bold">{{ totalCount }} Schemes</span>
                        </div>
                    </div>
                </div>

                <!-- Central & State Funds Released -->
                <div class="bg-white p-4.5 rounded-xl border border-emerald-200 shadow-2xs flex flex-col justify-between relative overflow-hidden">
                    <div class="flex items-center justify-between text-slate-500 mb-2">
                        <span class="text-xs font-bold uppercase tracking-wider text-emerald-800">CS &amp; SS Released</span>
                        <span class="p-1.5 bg-emerald-50 text-emerald-700 rounded-lg">🏛️ ₹ Cr</span>
                    </div>
                    <div>
                        <div class="text-2xl sm:text-3xl font-black text-emerald-950 leading-tight">
                            ₹{{ totalReleasedCr }} <span class="text-sm font-semibold text-slate-500">Cr</span>
                        </div>
                        <div class="text-[11px] text-slate-600 mt-1 flex items-center justify-between font-medium">
                            <span class="text-emerald-700 font-semibold">State Rel: ₹{{ totalStateReleasedCr }} Cr</span>
                            <span class="text-slate-500 font-semibold text-[10px]">Exec: ₹{{ totalExecutedCr }} Cr</span>
                        </div>
                    </div>
                </div>

                <!-- Ongoing Schemes (Active) -->
                <div class="bg-white p-4.5 rounded-xl border border-slate-200 shadow-2xs flex flex-col justify-between">
                    <div class="flex items-center justify-between text-slate-500 mb-2">
                        <span class="text-xs font-bold uppercase tracking-wider text-amber-800">Ongoing Portfolio</span>
                        <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-200">
                            {{ ongoingCount }} Active
                        </span>
                    </div>
                    <div>
                        <div class="text-2xl sm:text-3xl font-black text-amber-950 leading-tight">
                            {{ ongoingCount }} <span class="text-base font-bold text-slate-600">in execution</span>
                        </div>
                        <div class="text-[11px] text-amber-700 mt-1 font-medium">
                            High Priority monitoring focus
                        </div>
                    </div>
                </div>

                <!-- Completed Schemes -->
                <div class="bg-white p-4.5 rounded-xl border border-slate-200 shadow-2xs flex flex-col justify-between">
                    <div class="flex items-center justify-between text-slate-500 mb-2">
                        <span class="text-xs font-bold uppercase tracking-wider text-emerald-800">Delivered Schemes</span>
                        <span class="p-1.5 bg-emerald-50 text-emerald-700 rounded-lg">✓</span>
                    </div>
                    <div>
                        <div class="text-2xl sm:text-3xl font-black text-emerald-950 leading-tight">
                            {{ completedCount }} <span class="text-base font-bold text-slate-600">delivered</span>
                        </div>
                        <div class="text-[11px] text-emerald-700 mt-1 font-medium">
                            100% physical completion verified
                        </div>
                    </div>
                </div>

                <!-- Average Physical Progress -->
                <div class="bg-white p-4.5 rounded-xl border border-slate-200 shadow-2xs flex flex-col justify-between">
                    <div class="flex items-center justify-between text-slate-500 mb-2">
                        <span class="text-xs font-bold uppercase tracking-wider text-blue-800">Average Physical Progress</span>
                        <span class="text-xs font-bold text-blue-900 bg-blue-50 px-2 py-0.5 rounded">% Metric</span>
                    </div>
                    <div>
                        <div class="text-2xl sm:text-3xl font-black text-blue-950 leading-tight">
                            {{ avgPhysicalProgress }}%
                        </div>
                        <div class="w-full bg-blue-100 rounded-full h-2 mt-2 overflow-hidden">
                            <div class="bg-blue-600 h-full rounded-full transition-all duration-500" :style="{ width: `${avgPhysicalProgress}%` }"></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ─── 1B. STATE-WISE QUICK COVERAGE & FILTER STRIP (ALL 9 STATES) ─── -->
            <div v-if="user?.role !== 'state_official' && stateQuickCards.length > 0" class="bg-white p-3.5 rounded-xl border border-slate-200 shadow-2xs space-y-2.5">
                <div class="flex items-center justify-between flex-wrap gap-2">
                    <span class="text-[11px] font-black uppercase tracking-wider text-slate-700">
                        State-Wise Scheme &amp; Release Coverage (Click State to Filter)
                    </span>
                    <span class="text-[11px] text-slate-500 font-medium">
                        9 Jurisdictions (8 Itemized State Sheets + Meghalaya Abstract)
                    </span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 xl:grid-cols-10 gap-2 text-xs">
                    <button
                        type="button"
                        @click="selectedState = 'ALL'"
                        :class="selectedState === 'ALL' ? 'bg-[#0F4C9F] text-white border-[#0F4C9F] shadow-xs' : 'bg-slate-50 hover:bg-blue-50 text-slate-800 border-slate-200'"
                        class="p-2 rounded-lg border text-left transition cursor-pointer"
                    >
                        <div class="font-black text-[11px] truncate">All States</div>
                        <div class="font-mono font-bold text-[11px] mt-0.5">{{ totalCount }} Schemes</div>
                        <div class="text-[9px]" :class="selectedState === 'ALL' ? 'text-blue-100' : 'text-slate-500'">₹{{ totalReleasedCr }} Cr CS</div>
                    </button>
                    <button
                        v-for="sc in stateQuickCards"
                        :key="sc.state"
                        type="button"
                        @click="selectedState = sc.state"
                        :class="selectedState === sc.state ? 'bg-[#0F4C9F] text-white border-[#0F4C9F] shadow-xs' : 'bg-slate-50 hover:bg-blue-50 text-slate-800 border-slate-200'"
                        class="p-2 rounded-lg border text-left transition cursor-pointer"
                    >
                        <div class="font-black text-[11px] truncate" :title="sc.state">{{ sc.state }}</div>
                        <div class="font-mono font-bold text-[11px] mt-0.5">
                            {{ sc.hasAbstractOnly ? 'Abstract' : `${sc.count} Schemes` }}
                        </div>
                        <div class="text-[9px] truncate" :class="selectedState === sc.state ? 'text-blue-100' : 'text-slate-500'">
                            ₹{{ sc.csReleasedCr }} Cr Rel
                        </div>
                    </button>
                </div>
            </div>

            <!-- ─── 2. ENTERPRISE FILTER & SEARCH TOOLBAR ─── -->
            <div class="bg-white p-3.5 rounded-xl border border-slate-200 shadow-2xs flex flex-col md:flex-row items-center justify-between gap-3 text-xs">
                <!-- Search Input -->
                <div class="w-full md:w-80 relative">
                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-slate-400">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                    </div>
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Search scheme code, name, division, state..."
                        class="w-full pl-9 pr-3 py-2 text-xs bg-slate-50 border border-slate-300 rounded-lg text-slate-900 placeholder-slate-400 focus:bg-white focus:ring-1 focus:ring-[#0F4C9F]"
                    />
                </div>

                <!-- Dropdowns & Status Pills -->
                <div class="flex items-center gap-2.5 flex-wrap w-full md:w-auto">
                    <!-- State Filter / Indicator -->
                    <div v-if="user?.role === 'state_official'" class="flex items-center gap-1.5 px-2.5 py-1.5 bg-blue-50 border border-blue-200 rounded-lg text-xs font-bold text-[#0F4C9F]">
                        <span class="w-1.5 h-1.5 rounded-full bg-[#0F4C9F]"></span>
                        <span>State: {{ user?.state || 'Assam' }}</span>
                    </div>
                    <div v-else class="flex items-center gap-1.5">
                        <span class="text-slate-500 font-bold uppercase text-[10px]">State:</span>
                        <select
                            v-model="selectedState"
                            class="py-1.5 px-2.5 text-xs bg-slate-50 border border-slate-300 rounded-lg text-slate-800 font-medium focus:bg-white"
                        >
                            <option value="ALL">All States</option>
                            <option v-for="st in availableStates.filter(s => s !== 'ALL')" :key="st" :value="st">
                                {{ st }}
                            </option>
                        </select>
                    </div>

                    <!-- Plan Period Filter -->
                    <div class="flex items-center gap-1.5">
                        <span class="text-slate-500 font-bold uppercase text-[10px]">Plan:</span>
                        <select
                            v-model="selectedPlan"
                            class="py-1.5 px-2.5 text-xs bg-slate-50 border border-slate-300 rounded-lg text-slate-800 font-medium focus:bg-white"
                        >
                            <option value="ALL">All Plans</option>
                            <option v-for="pl in availablePlans.filter(p => p !== 'ALL')" :key="pl" :value="pl">
                                {{ pl }}
                            </option>
                        </select>
                    </div>

                    <!-- Financial Year Filter -->
                    <div class="flex items-center gap-1.5">
                        <span class="text-slate-500 font-bold uppercase text-[10px]">FY:</span>
                        <select
                            v-model="selectedFY"
                            class="py-1.5 px-2.5 text-xs bg-slate-50 border border-slate-300 rounded-lg text-slate-800 font-medium focus:bg-white"
                        >
                            <option value="ALL">All Financial Years</option>
                            <option v-for="fy in availableFYs.filter(f => f !== 'ALL')" :key="fy" :value="fy">
                                FY {{ fy }}
                            </option>
                        </select>
                    </div>

                    <!-- Status Filter Pills -->
                    <div class="inline-flex rounded-lg bg-slate-100 p-0.5 border border-slate-200 flex-wrap">
                        <button
                            type="button"
                            @click="statusFilter = 'ALL'"
                            :class="statusFilter === 'ALL' ? 'bg-white text-slate-900 font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
                            class="px-2.5 py-1 rounded-md text-[11px] transition cursor-pointer"
                        >
                            All ({{ totalCount }})
                        </button>
                        <button
                            type="button"
                            @click="statusFilter = 'PENDING_BB'"
                            :class="statusFilter === 'PENDING_BB' ? 'bg-blue-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
                            class="px-2.5 py-1 rounded-md text-[11px] transition cursor-pointer flex items-center gap-1.5"
                        >
                            <span>Pending at BB</span>
                            <span
                                class="px-1.5 py-0.2 rounded-full text-[10px] font-bold font-mono"
                                :class="statusFilter === 'PENDING_BB' ? 'bg-white text-blue-700' : 'bg-slate-200 text-slate-700'"
                            >
                                {{ pendingBBCount }}
                            </span>
                        </button>
                        <button
                            type="button"
                            @click="statusFilter = 'PENDING_MOJS'"
                            :class="statusFilter === 'PENDING_MOJS' ? 'bg-purple-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
                            class="px-2.5 py-1 rounded-md text-[11px] transition cursor-pointer flex items-center gap-1.5"
                        >
                            <span>Pending at MoJS</span>
                            <span
                                class="px-1.5 py-0.2 rounded-full text-[10px] font-bold font-mono"
                                :class="statusFilter === 'PENDING_MOJS' ? 'bg-white text-purple-700' : 'bg-slate-200 text-slate-700'"
                            >
                                {{ pendingMoJSCount }}
                            </span>
                        </button>
                        <button
                            type="button"
                            @click="statusFilter = 'ONGOING'"
                            :class="statusFilter === 'ONGOING' ? 'bg-amber-500 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
                            class="px-2.5 py-1 rounded-md text-[11px] transition cursor-pointer"
                        >
                            Ongoing ({{ ongoingCount }})
                        </button>
                        <button
                            type="button"
                            @click="statusFilter = 'COMPLETED'"
                            :class="statusFilter === 'COMPLETED' ? 'bg-emerald-600 text-white font-bold shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
                            class="px-2.5 py-1 rounded-md text-[11px] transition cursor-pointer"
                        >
                            Done ({{ completedCount }})
                        </button>
                    </div>
                </div>
            </div>

            <!-- ─── 3. ENTERPRISE DATA TABLE ─── -->
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xs overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="bg-[#0F4C9F] text-white font-bold uppercase tracking-wider text-[10px]">
                                <th class="py-3 px-2.5 text-center w-10">#</th>
                                <th class="py-3 px-3 min-w-[125px] sticky left-0 z-10 bg-[#0F4C9F]">Scheme Code</th>
                                <th class="py-3 px-3 min-w-[230px]">Project Name</th>
                                <th class="py-3 px-3 min-w-[140px]">Division &amp; State / Basin</th>
                                <th class="py-3 px-3 text-right min-w-[100px]">5. S. Cost</th>
                                <th class="py-3 px-3 text-center min-w-[105px]">6. Phy Progress</th>
                                <th class="py-3 px-3 text-right min-w-[105px]">7. Executed Amt</th>
                                <th class="py-3 px-3 text-center min-w-[85px]">8. Funding Ratio</th>
                                <th class="py-3 px-3 text-right min-w-[105px]">9. Central Share</th>
                                <th class="py-3 px-3 text-right min-w-[105px] bg-[#0c3f84]">10. State Share</th>
                                <th class="py-3 px-3 text-right min-w-[105px]">11. C.S. Released</th>
                                <th class="py-3 px-3 text-right min-w-[110px] bg-[#0c3f84]">12. S. Share Released</th>
                                <th class="py-3 px-3 text-right min-w-[100px]">13. C.S. Balance</th>
                                <th class="py-3 px-3 text-right min-w-[110px]">14. State Share Bal</th>
                                <th class="py-3 px-3 text-right min-w-[125px]">15. Funding Proposal</th>
                                <th class="py-3 px-3 text-right min-w-[140px] bg-[#0a3673]">BB Recommend (Amt &amp; Date)</th>
                                <th class="py-3 px-3 text-center min-w-[120px]">Status &amp; Claims</th>
                                <th class="py-3 px-3 text-center min-w-[80px]">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-800">
                            <template v-for="(scheme, index) in paginatedSchemes" :key="scheme.id">
                                <tr
                                    :class="[
                                        expandedSchemeId === scheme.id ? 'bg-blue-50/50' : (index % 2 === 0 ? 'bg-white' : 'bg-slate-50/40'),
                                        'hover:bg-blue-50/30 transition'
                                    ]"
                                >
                                    <!-- Index -->
                                    <td class="py-2.5 px-2.5 text-center font-mono text-slate-400 font-bold">
                                        {{ (currentPage - 1) * perPage + index + 1 }}
                                    </td>

                                    <!-- Scheme Code (Sticky) -->
                                    <td class="py-2.5 px-3 font-mono sticky left-0 z-10 bg-white border-r border-slate-100">
                                        <span class="inline-block px-2 py-0.5 rounded text-[11px] font-bold bg-blue-100 text-[#0F4C9F] uppercase border border-blue-200 whitespace-nowrap">
                                            {{ scheme.scheme_code }}
                                        </span>
                                        <span v-if="scheme.plan_period" class="text-[10px] text-slate-500 font-semibold block mt-0.5 whitespace-nowrap">
                                            {{ scheme.plan_period }}
                                        </span>
                                    </td>

                                    <!-- Project Name -->
                                    <td class="py-2.5 px-3">
                                        <div class="font-bold text-slate-900 leading-snug line-clamp-2" :title="scheme.scheme_name">
                                            {{ scheme.scheme_name }}
                                        </div>
                                    </td>

                                    <!-- Division, State & Basin -->
                                    <td class="py-2.5 px-3">
                                        <div class="font-bold text-slate-900">{{ scheme.state || 'Assam' }}</div>
                                        <div class="text-[10px] text-slate-600 font-semibold truncate max-w-[140px]">
                                            {{ scheme.division || scheme.district || 'State WRD' }}
                                        </div>
                                        <div class="text-[10px] text-blue-700 font-semibold flex items-center gap-1 mt-0.5 whitespace-nowrap">
                                            <span>🌊</span> {{ scheme.river_basin || 'Brahmaputra' }}
                                        </div>
                                    </td>

                                    <!-- 5. S. Cost (Sanctioned / Estimated Cost) -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap">
                                        <div class="font-black text-slate-900 text-xs">
                                            ₹{{ fmtCr(scheme.sanctioned_amount_cr) }} Cr
                                        </div>
                                        <div class="text-[10px] text-slate-500">
                                            ₹{{ fmtLakh(scheme.sanctioned_amount_cr, scheme.estimated_cost_lakh) }} L
                                        </div>
                                    </td>

                                    <!-- 6. Physical Progress -->
                                    <td class="py-2.5 px-3 text-center">
                                        <div class="flex items-center justify-between text-[11px] font-bold text-slate-700 mb-1">
                                            <span>{{ parseFloat(scheme.physical_progress_pct || 0) }}%</span>
                                            <span v-if="scheme.physical_status === 'Completed'" class="text-emerald-600 font-bold text-[10px]">Done</span>
                                        </div>
                                        <div class="w-full bg-slate-200 h-1.5 rounded-full overflow-hidden">
                                            <div
                                                class="h-full rounded-full transition-all duration-300"
                                                :class="scheme.physical_status === 'Completed' || parseFloat(scheme.physical_progress_pct) >= 95 ? 'bg-emerald-500' : (parseFloat(scheme.physical_progress_pct) >= 40 ? 'bg-amber-500' : 'bg-blue-600')"
                                                :style="{ width: `${Math.min(100, parseFloat(scheme.physical_progress_pct || 0))}%` }"
                                            ></div>
                                        </div>
                                        <div v-if="scheme.metadata?.bb_verified_progress_pct" class="mt-1">
                                            <span class="inline-flex items-center gap-0.5 text-[9px] font-bold text-blue-800 bg-blue-50 px-1.5 py-0.5 rounded border border-blue-200">
                                                🛡️ BB: {{ scheme.metadata.bb_verified_progress_pct }}%
                                            </span>
                                        </div>
                                    </td>

                                    <!-- 7. Executed Amount -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap">
                                        <div class="font-bold text-slate-900 text-xs">
                                            ₹{{ fmtCr(scheme.executed_amount_cr) }} Cr
                                        </div>
                                        <div class="text-[10px] text-slate-500">
                                            ₹{{ fmtLakh(scheme.executed_amount_cr, scheme.fund_utilised_total_lakh) }} L
                                        </div>
                                    </td>

                                    <!-- 8. Funding Ratio -->
                                    <td class="py-2.5 px-3 text-center font-mono text-xs whitespace-nowrap">
                                        <span class="inline-block px-2 py-0.5 rounded bg-indigo-50 text-indigo-900 border border-indigo-200 font-bold text-[11px]">
                                            {{ scheme.funding_ratio || ((scheme.central_share_pct || 90) + ':' + (scheme.state_share_pct || 10)) }}
                                        </span>
                                    </td>

                                    <!-- 9. Central Share -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap">
                                        <div class="font-bold text-blue-950 text-xs">
                                            ₹{{ fmtCr(scheme.central_share_entitlement_cr ?? scheme.central_share_cr) }} Cr
                                        </div>
                                        <div class="text-[10px] text-slate-500">
                                            ₹{{ fmtLakh(scheme.central_share_entitlement_cr ?? scheme.central_share_cr) }} L
                                        </div>
                                    </td>

                                    <!-- 10. State Share -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap bg-purple-50/30">
                                        <div class="font-bold text-purple-950 text-xs">
                                            ₹{{ fmtCr(scheme.state_share_entitlement_cr ?? scheme.state_share_cr) }} Cr
                                        </div>
                                        <div class="text-[10px] text-purple-700">
                                            ₹{{ fmtLakh(scheme.state_share_entitlement_cr ?? scheme.state_share_cr) }} L
                                        </div>
                                    </td>

                                    <!-- 11. C.S. Released -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap">
                                        <div class="font-black text-emerald-900 text-xs">
                                            ₹{{ fmtCr(scheme.released_central_share_cr) }} Cr
                                        </div>
                                        <div class="text-[10px] text-emerald-700">
                                            ₹{{ fmtLakh(scheme.released_central_share_cr, scheme.fund_utilised_cs_lakh) }} L
                                        </div>
                                    </td>

                                    <!-- 12. S. Share Released -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap bg-teal-50/30">
                                        <div class="font-black text-teal-900 text-xs">
                                            ₹{{ fmtCr(scheme.released_state_share_cr ?? scheme.state_share_released_cr) }} Cr
                                        </div>
                                        <div class="text-[10px] text-teal-700">
                                            ₹{{ fmtLakh(scheme.released_state_share_cr ?? scheme.state_share_released_cr, scheme.fund_utilised_ss_lakh) }} L
                                        </div>
                                    </td>

                                    <!-- 13. C.S. Balance -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap">
                                        <div class="font-bold text-slate-900 text-xs" :class="parseFloat(scheme.balance_central_share_cr) > 0 ? 'text-amber-800' : 'text-slate-400'">
                                            ₹{{ fmtCr(scheme.balance_central_share_cr) }} Cr
                                        </div>
                                        <div v-if="parseFloat(scheme.sheet_fund_req_cs_cr) > 0" class="text-[9px] text-blue-700 font-semibold">
                                            Req CS: ₹{{ fmtCr(scheme.sheet_fund_req_cs_cr) }} Cr
                                        </div>
                                    </td>

                                    <!-- 14. State Share Balance -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap">
                                        <div class="font-bold text-xs" :class="parseFloat(scheme.balance_state_share_cr) > 0 ? 'text-orange-800' : 'text-slate-400'">
                                            ₹{{ fmtCr(scheme.balance_state_share_cr) }} Cr
                                        </div>
                                        <div v-if="parseFloat(scheme.sheet_fund_req_ss_cr) > 0" class="text-[9px] text-orange-700 font-semibold">
                                            Req SS: ₹{{ fmtCr(scheme.sheet_fund_req_ss_cr) }} Cr
                                        </div>
                                    </td>

                                    <!-- 15. Funding Proposal Amount -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap">
                                        <template v-if="parseFloat(scheme.funding_proposal_amount_cr) > 0">
                                            <div class="font-black text-[#0F4C9F] text-xs">
                                                ₹{{ fmtCr(scheme.funding_proposal_amount_cr) }} Cr
                                            </div>
                                            <span
                                                v-if="scheme.active_claim"
                                                class="inline-block text-[9px] font-sans font-bold px-1.5 py-0.5 rounded bg-blue-100 text-blue-900 border border-blue-200 mt-0.5"
                                            >
                                                Claim #{{ scheme.active_claim.id }} ({{ (scheme.active_claim.status || '').replace(/_/g, ' ') }})
                                            </span>
                                            <span
                                                v-else-if="scheme.funding_proposal_source === 'SHEET_REQ'"
                                                class="inline-block text-[9px] font-sans font-semibold px-1.5 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 mt-0.5"
                                            >
                                                Fund Req. Pending
                                            </span>
                                        </template>
                                        <span v-else class="text-slate-400 text-xs">—</span>
                                    </td>

                                    <!-- BB Recommendation (Amount & Date) -->
                                    <td class="py-2.5 px-3 text-right font-mono whitespace-nowrap bg-indigo-50/30">
                                        <template v-if="scheme.bb_recommended_amount_cr !== null && scheme.bb_recommended_amount_cr !== undefined">
                                            <div class="font-black text-indigo-950 text-xs">
                                                ₹{{ fmtCr(scheme.bb_recommended_amount_cr) }} Cr
                                            </div>
                                            <div class="text-[10px] font-sans font-bold text-indigo-700 mt-0.5">
                                                📅 {{ scheme.bb_recommended_date_label || scheme.bb_recommended_date || 'Date Pending' }}
                                            </div>
                                        </template>
                                        <template v-else-if="scheme.active_claim && ['SUBMITTED_TO_BB', 'BB_MONITORING_PENDING'].includes(scheme.active_claim.status)">
                                            <Link
                                                v-if="['board_official', 'super_admin'].includes(user?.role)"
                                                :href="route('monitoring-requests.report.create', scheme.active_claim.id)"
                                                class="inline-block px-2 py-1 rounded bg-indigo-600 hover:bg-indigo-700 text-white text-[10px] font-sans font-bold transition shadow-2xs"
                                            >
                                                + Add BB Rec.
                                            </Link>
                                            <span v-else class="text-[10px] font-sans font-semibold text-amber-700 italic">Awaiting BB</span>
                                        </template>
                                        <span v-else class="text-slate-400 text-xs">—</span>
                                    </td>

                                    <!-- Status & Claims -->
                                    <td class="py-2.5 px-3 text-center whitespace-nowrap">
                                        <div
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold"
                                            :class="scheme.physical_status === 'Completed' || parseFloat(scheme.physical_progress_pct) >= 100 ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-amber-100 text-amber-900 border border-amber-300'"
                                        >
                                            <span class="w-1.5 h-1.5 rounded-full" :class="scheme.physical_status === 'Completed' || parseFloat(scheme.physical_progress_pct) >= 100 ? 'bg-emerald-500' : 'bg-amber-500 animate-pulse'"></span>
                                            {{ scheme.physical_status === 'Completed' || parseFloat(scheme.physical_progress_pct) >= 100 ? 'Completed' : 'Ongoing' }}
                                        </div>
                                        <div v-if="isSchemePendingBB(scheme)" class="mt-1">
                                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[9px] font-bold bg-blue-100 text-blue-900 border border-blue-200">
                                                Pending at BB
                                            </span>
                                        </div>
                                        <div v-else-if="isSchemePendingMoJS(scheme)" class="mt-1">
                                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[9px] font-bold bg-purple-100 text-purple-900 border border-purple-200">
                                                Pending at MoJS
                                            </span>
                                        </div>
                                        <div class="text-[10px] text-slate-500 mt-0.5">
                                            {{ scheme.payment_requests?.length || 0 }} Claims
                                        </div>
                                    </td>

                                    <!-- Actions -->
                                    <td class="py-2.5 px-3 text-center whitespace-nowrap">
                                        <button
                                            type="button"
                                            @click="toggleExpand(scheme.id)"
                                            class="px-2.5 py-1 rounded bg-slate-100 hover:bg-[#0F4C9F] text-slate-700 hover:text-white font-bold text-[11px] transition shadow-2xs cursor-pointer"
                                        >
                                            {{ expandedSchemeId === scheme.id ? '▲ Close' : '▼ Details' }}
                                        </button>
                                    </td>
                                </tr>

                                <!-- Expanded Row Drawer: Dossier & Quick Actions -->
                                <tr v-if="expandedSchemeId === scheme.id" class="bg-blue-50/40 border-b border-blue-200">
                                    <td colspan="18" class="p-4 sm:p-5">
                                        <div class="bg-white p-4 rounded-xl border border-blue-200 shadow-sm space-y-4">
                                            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                                                <div>
                                                    <span class="text-[10px] font-bold uppercase tracking-wider text-blue-700 bg-blue-50 px-2 py-0.5 rounded border border-blue-200">
                                                        Project Technical Baseline
                                                    </span>
                                                    <h4 class="text-sm font-bold text-slate-900 mt-1">
                                                        {{ scheme.scheme_name }} ({{ scheme.scheme_code }})
                                                    </h4>
                                                </div>
                                                <div class="flex items-center gap-2 flex-wrap">
                                                    <!-- State Official & Super Admin Claim Actions -->
                                                    <template v-if="['state_official', 'super_admin'].includes(user?.role)">
                                                        <template v-if="scheme.has_active_claim && scheme.active_claim">
                                                            <Link
                                                                :href="route('fund-release.show', scheme.active_claim.id)"
                                                                class="px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded shadow-xs transition flex items-center gap-1.5"
                                                                :title="'Claim #' + scheme.active_claim.id + ' is under review (' + (scheme.active_claim.status || '').replace(/_/g, ' ') + '). Instalment #' + (scheme.next_suggested_instalment || 2) + ' unlocks once this claim is approved by MoJS.'"
                                                            >
                                                                <span>⏳</span> Claim #{{ scheme.active_claim.id }} in Progress ({{ (scheme.active_claim.status || '').replace(/_/g, ' ') }})
                                                            </Link>
                                                            <Link
                                                                v-if="['DRAFT', 'NEEDS_CORRECTION'].includes(scheme.active_claim.status)"
                                                                :href="route('fund-release.edit', scheme.active_claim.id)"
                                                                class="px-2.5 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold rounded shadow-xs transition flex items-center gap-1"
                                                            >
                                                                <span>✏️</span> Resume/Edit
                                                            </Link>
                                                        </template>
                                                        <template v-else-if="scheme.balance_central_share_cr > 0 || (scheme.approved_claims_release_cr && scheme.approved_claims_release_cr > 0)">
                                                            <Link
                                                                :href="route('fund-release.create', { scheme_id: scheme.id })"
                                                                class="px-3 py-1.5 bg-[#0F4C9F] hover:bg-[#0c3c7d] text-white text-xs font-bold rounded shadow-xs transition flex items-center gap-1.5"
                                                            >
                                                                <span>⚡</span> Initiate Next Claim (Instalment #{{ scheme.next_suggested_instalment || 1 }})
                                                            </Link>
                                                        </template>
                                                        <template v-else>
                                                            <span class="px-2.5 py-1.5 bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-bold rounded flex items-center gap-1">
                                                                <span>✓</span> Central Assistance Fully Released
                                                            </span>
                                                        </template>
                                                    </template>

                                                    <!-- MoJS Ministry & Brahmaputra Board Status Information -->
                                                    <template v-else>
                                                        <template v-if="scheme.has_active_claim && scheme.active_claim">
                                                            <Link
                                                                :href="route('fund-release.show', scheme.active_claim.id)"
                                                                class="px-3 py-1.5 bg-amber-50 hover:bg-amber-100 border border-amber-300 text-amber-900 text-xs font-bold rounded shadow-2xs transition flex items-center gap-1.5"
                                                                :title="'Click to view dossier and take action on Claim #' + scheme.active_claim.id"
                                                            >
                                                                <span>⏳</span> Claim #{{ scheme.active_claim.id }} (Instalment #{{ scheme.active_claim.instalment_number }}) Under Review: {{ (scheme.active_claim.status || '').replace(/_/g, ' ') }} &rarr;
                                                            </Link>
                                                        </template>
                                                        <template v-else-if="scheme.next_suggested_instalment > 1 && (scheme.balance_central_share_cr > 0 || !scheme.balance_central_share_cr)">
                                                            <span
                                                                class="px-3 py-1.5 bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold rounded flex items-center gap-1.5"
                                                                title="Settlement completed. State official is unlocked to submit the next instalment claim."
                                                            >
                                                                <span>✓</span> Instalment #{{ scheme.next_suggested_instalment - 1 }} Settled &bull; State Can Submit Instalment #{{ scheme.next_suggested_instalment }}
                                                            </span>
                                                        </template>
                                                        <template v-else-if="scheme.balance_central_share_cr <= 0 && scheme.released_central_share_cr > 0">
                                                            <span class="px-2.5 py-1.5 bg-slate-100 border border-slate-300 text-slate-700 text-xs font-bold rounded flex items-center gap-1">
                                                                <span>✓</span> Central Share Fully Disbursed
                                                            </span>
                                                        </template>
                                                        <template v-else>
                                                            <span class="px-2.5 py-1 bg-slate-50 border border-slate-200 text-slate-600 text-xs font-medium rounded flex items-center gap-1">
                                                                <span>ℹ️</span> Awaiting State Claim Submission (Instalment #1)
                                                            </span>
                                                        </template>
                                                    </template>
                                                </div>
                                            </div>

                                            <!-- Grid Details (Complete 5-15 Metrics & BB Recommendation) -->
                                            <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-3 text-xs">
                                                <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                                                    <span class="text-[10px] text-slate-500 font-bold uppercase block">Division / Basin</span>
                                                    <strong class="text-slate-800 block truncate">{{ scheme.division || scheme.district || 'State WRD' }}</strong>
                                                    <span class="text-[10px] text-blue-700 font-semibold">{{ scheme.river_basin || 'Brahmaputra' }}</span>
                                                </div>
                                                <div class="bg-slate-50 p-2.5 rounded-lg border border-slate-200">
                                                    <span class="text-[10px] text-slate-500 font-bold uppercase block">S. Cost / Executed Amt</span>
                                                    <strong class="text-slate-900 block">₹{{ fmtCr(scheme.sanctioned_amount_cr) }} Cr</strong>
                                                    <span class="text-[10px] text-slate-600">Exec: ₹{{ fmtCr(scheme.executed_amount_cr) }} Cr</span>
                                                </div>
                                                <div class="bg-blue-50 p-2.5 rounded-lg border border-blue-200">
                                                    <span class="text-[10px] text-blue-700 font-bold uppercase block">Central Share ({{ scheme.central_share_pct || 90 }}%)</span>
                                                    <strong class="text-blue-950 block">₹{{ fmtCr(scheme.central_share_entitlement_cr ?? scheme.central_share_cr) }} Cr</strong>
                                                    <span class="text-[10px] text-emerald-700 font-semibold">Rel: ₹{{ fmtCr(scheme.released_central_share_cr) }} Cr | Bal: ₹{{ fmtCr(scheme.balance_central_share_cr) }} Cr</span>
                                                </div>
                                                <div class="bg-purple-50 p-2.5 rounded-lg border border-purple-200">
                                                    <span class="text-[10px] text-purple-700 font-bold uppercase block">State Share ({{ scheme.state_share_pct || 10 }}%)</span>
                                                    <strong class="text-purple-950 block">₹{{ fmtCr(scheme.state_share_entitlement_cr ?? scheme.state_share_cr) }} Cr</strong>
                                                    <span class="text-[10px] text-teal-700 font-semibold">Rel: ₹{{ fmtCr(scheme.released_state_share_cr ?? scheme.state_share_released_cr) }} Cr | Bal: ₹{{ fmtCr(scheme.balance_state_share_cr) }} Cr</span>
                                                </div>
                                                <div class="bg-sky-50 p-2.5 rounded-lg border border-sky-200">
                                                    <span class="text-[10px] text-sky-800 font-bold uppercase block">Funding Proposal Amt</span>
                                                    <strong class="text-[#0F4C9F] font-black block">₹{{ fmtCr(scheme.funding_proposal_amount_cr) }} Cr</strong>
                                                    <span class="text-[10px] text-slate-600">{{ scheme.active_claim ? ('Active Claim #' + scheme.active_claim.id) : (parseFloat(scheme.sheet_fund_req_total_cr) > 0 ? 'Sheet Requirement' : 'None Active') }}</span>
                                                </div>
                                                <div class="bg-indigo-50 p-2.5 rounded-lg border border-indigo-200">
                                                    <span class="text-[10px] text-indigo-800 font-bold uppercase block">BB Recommended</span>
                                                    <strong class="text-indigo-950 font-black block">{{ scheme.bb_recommended_amount_cr !== null && scheme.bb_recommended_amount_cr !== undefined ? ('₹' + fmtCr(scheme.bb_recommended_amount_cr) + ' Cr') : 'Pending BB' }}</strong>
                                                    <span class="text-[10px] text-indigo-700 font-semibold">{{ scheme.bb_recommended_date_label ? ('Date: ' + scheme.bb_recommended_date_label) : 'No Date Yet' }}</span>
                                                </div>

                                                <!-- MoJS Sanction Order Reference -->
                                                <div v-if="scheme.latest_sanction_order_no" class="bg-slate-50 p-2.5 rounded-lg border border-slate-200 col-span-2 sm:col-span-4 lg:col-span-6 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                                                    <div class="font-bold text-slate-800">
                                                        <span>MoJS Central Sanction Order: </span>
                                                        <span class="font-mono text-indigo-700">{{ scheme.latest_sanction_order_no }}</span>
                                                        <span v-if="scheme.latest_sanction_order_date" class="text-slate-500 font-normal ml-1">({{ scheme.latest_sanction_order_date }})</span>
                                                    </div>
                                                    <a
                                                        v-if="scheme.latest_sanction_order_doc_path"
                                                        :href="scheme.latest_sanction_order_doc_path"
                                                        target="_blank"
                                                        class="px-2.5 py-1 bg-white hover:bg-slate-100 text-[#0F4C9F] font-bold rounded border border-slate-300 text-[11px] shadow-2xs transition shrink-0"
                                                    >
                                                        View Order PDF &rarr;
                                                    </a>
                                                </div>

                                                <!-- BB Verified Progress Card -->
                                                <div v-if="scheme.metadata?.bb_verified_progress_pct" class="bg-blue-50 p-2.5 rounded-lg border border-blue-200 col-span-2 sm:col-span-4 lg:col-span-6 flex items-center justify-between">
                                                    <div class="flex items-center gap-2">
                                                        <span class="text-lg">🛡️</span>
                                                        <div>
                                                            <div class="font-bold text-xs text-blue-950">
                                                                Brahmaputra Board Verified Progress: <span class="text-sm font-black text-[#0F4C9F]">{{ scheme.metadata.bb_verified_progress_pct }}%</span>
                                                            </div>
                                                            <div class="text-[11px] text-blue-700">
                                                                Authoritative progress certified from statutory on-site inspection
                                                                <span v-if="scheme.metadata.bb_inspection_date"> on {{ formatDate(scheme.metadata.bb_inspection_date) }}</span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <span class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-blue-200 text-[#0F4C9F]">BB Verified</span>
                                                </div>
                                            </div>

                                            <!-- Payment Requests on this Scheme -->
                                            <div v-if="scheme.payment_requests && scheme.payment_requests.length > 0" class="border-t border-slate-100 pt-3">
                                                <span class="text-xs font-bold text-slate-700 block mb-2">Claim &amp; Release History ({{ scheme.payment_requests.length }} entries):</span>
                                                <div class="space-y-2">
                                                    <div
                                                        v-for="pr in scheme.payment_requests"
                                                        :key="pr.id"
                                                        class="p-3 rounded-lg border text-xs transition"
                                                        :class="pr.status === 'APPROVED' ? 'bg-emerald-50/40 border-emerald-200' : (pr.status === 'NEEDS_CORRECTION' ? 'bg-amber-50/50 border-amber-300' : 'bg-slate-50 border-slate-200')"
                                                    >
                                                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                                            <div class="flex items-center gap-2 flex-wrap">
                                                                <span class="font-mono font-bold text-blue-950 bg-blue-100 px-2 py-0.5 rounded text-[11px]">
                                                                    #CLAIM-{{ pr.id }}
                                                                </span>
                                                                <span class="text-slate-700 font-semibold text-[11px]">
                                                                    Instalment {{ pr.instalment_number || 1 }}
                                                                </span>
                                                                <span class="text-slate-600 font-mono text-[11px]">
                                                                    Claimed: <strong class="text-slate-900">₹{{ pr.requested_amount_cr }} Cr</strong>
                                                                </span>

                                                                <!-- Approved Release Pill -->
                                                                <span
                                                                    v-if="pr.status === 'APPROVED'"
                                                                    class="px-2 py-0.5 rounded text-[11px] font-black bg-emerald-600 text-white shadow-2xs inline-flex items-center gap-1"
                                                                >
                                                                    <span>✓ Sanctioned &amp; Released:</span>
                                                                    <span>₹{{ pr.approved_amount_cr || pr.requested_amount_cr }} Cr</span>
                                                                </span>

                                                                <span v-if="pr.bb_monitoring_report?.bb_physical_progress_pct" class="text-[10px] font-bold px-2 py-0.5 rounded bg-blue-50 text-blue-800 border border-blue-200">
                                                                    🛡️ BB Progress: {{ pr.bb_monitoring_report.bb_physical_progress_pct }}%
                                                                </span>
                                                            </div>

                                                            <div class="flex items-center gap-2 shrink-0">
                                                                <span
                                                                    :class="{
                                                                        'bg-emerald-100 text-emerald-900 border-emerald-300': pr.status === 'APPROVED',
                                                                        'bg-amber-100 text-amber-900 border-amber-300': pr.status === 'NEEDS_CORRECTION',
                                                                        'bg-blue-100 text-blue-800 border-blue-200': pr.status !== 'APPROVED' && pr.status !== 'NEEDS_CORRECTION'
                                                                    }"
                                                                    class="text-[10px] font-bold px-2 py-0.5 rounded border uppercase"
                                                                >
                                                                    {{ pr.status }}
                                                                </span>
                                                                <Link
                                                                    v-if="pr.status === 'NEEDS_CORRECTION' && ['state_official', 'state', 'super_admin'].includes(user?.role)"
                                                                    :href="route('fund-release.edit', pr.id)"
                                                                    class="px-2 py-0.5 rounded bg-amber-600 hover:bg-amber-700 text-white font-bold text-[10px] transition inline-flex items-center gap-1"
                                                                >
                                                                    <span>✏️ Correct Claim</span>
                                                                </Link>
                                                                <Link :href="route('fund-release.show', pr.id)" class="text-[#0F4C9F] font-bold hover:underline inline-flex items-center gap-0.5">
                                                                    <span>View Dossier</span>
                                                                    <span>&rarr;</span>
                                                                </Link>
                                                            </div>
                                                        </div>

                                                        <!-- Sanction Order Details -->
                                                        <div v-if="pr.status === 'APPROVED' && pr.sanction_order_no" class="mt-2 pt-2 border-t border-emerald-200/60 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-[11px]">
                                                            <div class="flex items-center gap-3 font-mono text-slate-700 shrink-0">
                                                                <div>
                                                                    <span class="text-slate-500 font-sans text-[10px] uppercase font-bold">Sanction Order:</span>
                                                                    <span class="font-bold text-slate-900 ml-1">{{ pr.sanction_order_no }}</span>
                                                                    <span v-if="pr.sanction_order_date" class="text-slate-500 font-sans text-[10px] ml-1">({{ formatDate(pr.sanction_order_date) }})</span>
                                                                </div>
                                                                <a
                                                                    v-if="pr.sanction_order_doc_path"
                                                                    :href="pr.sanction_order_doc_path"
                                                                    target="_blank"
                                                                    class="inline-flex items-center gap-1 px-2 py-0.5 bg-white hover:bg-blue-50 text-[#0F4C9F] font-sans font-bold text-[10px] rounded border border-blue-200 transition"
                                                                    title="Download MoJS Sanction Order PDF"
                                                                >
                                                                    <svg class="w-3 h-3 text-[#0F4C9F]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                                    </svg>
                                                                    <span>Download Sanction Order</span>
                                                                </a>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </template>

                            <!-- Empty / Abstract-Only State Row -->
                            <tr v-if="paginatedSchemes.length === 0">
                                <td colspan="18" class="p-6 text-center">
                                    <div v-if="selectedStateAbstract && selectedStateAbstract.state === 'Meghalaya'" class="max-w-2xl mx-auto p-4 rounded-xl bg-blue-50 border border-blue-200 text-slate-800 space-y-1.5">
                                        <div class="text-sm font-black text-[#0F4C9F]">
                                            Meghalaya — Official Brahmaputra Board Abstract Record
                                        </div>
                                        <p class="text-xs text-slate-700">
                                            Per Sheet 1 (<strong>Abstract of CS Released</strong>): XI Plan Funds Released = <strong>₹{{ parseFloat(selectedStateAbstract.xi_released_cr || 0).toFixed(2) }} Cr</strong> &bull; Total Funds Released = <strong>₹{{ parseFloat(selectedStateAbstract.total_released_cr || 0).toFixed(2) }} Cr</strong> &bull; Pending Balance = <strong>₹{{ parseFloat(selectedStateAbstract.balance_total_cr || 0).toFixed(2) }} Cr</strong>.
                                        </p>
                                        <p class="text-[11px] text-slate-500 italic">
                                            0 itemized state schemes are listed for Meghalaya in the Master Workbook. Use "+ Add Scheme / Import" above to register a new scheme under Meghalaya.
                                        </p>
                                    </div>
                                    <span v-else class="text-slate-500 italic">No schemes match your selected search or filter criteria.</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination Bar -->
                <div class="bg-slate-50 border-t border-slate-200 px-4 py-3 flex items-center justify-between text-xs text-slate-600">
                    <div>
                        Showing <strong>{{ filteredSchemes.length > 0 ? (currentPage - 1) * perPage + 1 : 0 }}</strong> to <strong>{{ Math.min(currentPage * perPage, filteredSchemes.length) }}</strong> of <strong>{{ filteredSchemes.length }}</strong> schemes
                    </div>

                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            @click="goToPage(currentPage - 1)"
                            :disabled="currentPage <= 1"
                            class="px-2.5 py-1 rounded bg-white border border-slate-300 disabled:opacity-40 hover:bg-slate-100 font-semibold"
                        >
                            &larr; Prev
                        </button>
                        <span class="px-2 font-bold text-slate-800">Page {{ currentPage }} of {{ totalPages }}</span>
                        <button
                            type="button"
                            @click="goToPage(currentPage + 1)"
                            :disabled="currentPage >= totalPages"
                            class="px-2.5 py-1 rounded bg-white border border-slate-300 disabled:opacity-40 hover:bg-slate-100 font-semibold"
                        >
                            Next &rarr;
                        </button>
                    </div>
                </div>
            </div>

        </div>

        <!-- ─── 4. MODAL: ADD SCHEME (DPR) / EXCEL INGESTION ─── -->
        <div v-if="isModalOpen" class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-2xl overflow-hidden animate-fade-in">
                <!-- Modal Header -->
                <div class="bg-[#0F4C9F] text-white p-4 flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <span class="text-lg">🏛️</span>
                        <div>
                            <h3 class="text-sm font-bold text-white">Add New FMBAP Scheme / Batch Import</h3>
                            <p class="text-[11px] text-blue-200">Register statutory scheme baseline in master catalogue</p>
                        </div>
                    </div>
                    <button @click="isModalOpen = false" class="p-1 rounded text-white/80 hover:text-white hover:bg-white/10 text-lg">&times;</button>
                </div>

                <!-- Modal Mode Tabs -->
                <div class="flex border-b border-slate-200 bg-slate-50 text-xs font-bold">
                    <button
                        type="button"
                        @click="modalMode = 'excel'"
                        :class="modalMode === 'excel' ? 'border-b-2 border-[#0F4C9F] text-[#0F4C9F] bg-white' : 'text-slate-500 hover:text-slate-800'"
                        class="flex-1 py-3 text-center transition"
                    >
                        📁 Excel Batch Ingestion (.xlsx)
                    </button>
                    <button
                        type="button"
                        @click="modalMode = 'manual'"
                        :class="modalMode === 'manual' ? 'border-b-2 border-[#0F4C9F] text-[#0F4C9F] bg-white' : 'text-slate-500 hover:text-slate-800'"
                        class="flex-1 py-3 text-center transition"
                    >
                        ✏️ Manual Scheme Entry (Single)
                    </button>
                </div>

                <!-- Modal Body: Excel Mode -->
                <div v-if="modalMode === 'excel'" class="p-6 space-y-4">
                    <div class="p-4 border-2 border-dashed border-slate-300 rounded-xl bg-slate-50 text-center relative hover:bg-slate-100 transition">
                        <input type="file" @change="onFileSelected" accept=".xlsx,.xls" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer" />
                        <svg class="w-8 h-8 text-slate-400 mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                        </svg>
                        <p class="text-xs font-bold text-slate-700">Click or drag &amp; drop FMBAP Master Excel Spreadsheet</p>
                        <p class="text-[11px] text-slate-400 mt-1">Supports standard .xlsx format</p>
                    </div>

                    <div v-if="isParsing" class="text-center py-3 text-xs text-blue-700 font-bold">
                        ⏳ Parsing spreadsheet rows...
                    </div>
                    <div v-if="parseError" class="p-3 bg-red-50 text-red-700 text-xs rounded border border-red-200">
                        {{ parseError }}
                    </div>

                    <div v-if="parsedRows.length > 0" class="p-3 bg-blue-50 border border-blue-200 rounded-lg text-xs flex items-center justify-between">
                        <span class="font-bold text-blue-900">Found {{ parsedRows.length }} schemes ready for ingestion.</span>
                        <button
                            type="button"
                            @click="commitImport"
                            :disabled="isImporting"
                            class="px-4 py-2 bg-[#0F4C9F] hover:bg-[#0c3c7d] text-white font-bold rounded shadow transition disabled:opacity-50"
                        >
                            {{ isImporting ? 'Ingesting...' : 'Import to Master Catalogue' }}
                        </button>
                    </div>
                </div>

                <!-- Modal Body: Manual Entry Mode -->
                <form v-else-if="modalMode === 'manual'" @submit.prevent="submitManualScheme" class="p-6 space-y-4 text-xs">
                    
                    <!-- Form Error Alert Banner -->
                    <div v-if="manualForm.hasErrors" class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-rose-800 text-xs">
                        <div class="font-bold flex items-center gap-1.5 mb-1 text-rose-900">
                            <span class="text-sm">⚠️</span> Scheme Could Not Be Saved:
                        </div>
                        <ul class="list-disc list-inside space-y-0.5 text-[11px] text-rose-700">
                            <li v-for="(err, key) in manualForm.errors" :key="key">{{ err }}</li>
                        </ul>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-bold text-slate-700">
                                    Scheme Code <span class="text-rose-500">*</span>
                                </label>
                                <button
                                    type="button"
                                    @click="fetchNextCode"
                                    :disabled="isFetchingCode"
                                    class="text-[11px] font-bold text-[#0F4C9F] hover:underline flex items-center gap-1 cursor-pointer disabled:opacity-50"
                                >
                                    <span>{{ isFetchingCode ? 'Generating...' : '✨ Next Free Code' }}</span>
                                </button>
                            </div>
                            <input
                                v-model="manualForm.scheme_code"
                                type="text"
                                :class="manualForm.errors.scheme_code ? 'border-rose-400 ring-1 ring-rose-400 bg-rose-50/40' : 'border-slate-300'"
                                class="w-full rounded-lg text-xs font-mono font-bold uppercase tracking-wider"
                                placeholder="e.g. AS-19"
                                required
                            />
                            <InputError :message="manualForm.errors.scheme_code" class="mt-1" />
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">State / UT <span class="text-rose-500">*</span></label>
                            <div v-if="user?.role === 'state_official'" class="w-full rounded-lg text-xs font-bold bg-slate-100 border border-slate-300 px-3 py-2 text-slate-800 flex items-center justify-between">
                                <span>{{ user?.state || 'Assam' }}</span>
                                <span class="text-[10px] text-blue-700 uppercase tracking-wider font-semibold">Locked</span>
                            </div>
                            <select
                                v-else
                                v-model="manualForm.state"
                                @change="fetchNextCode"
                                :class="manualForm.errors.state ? 'border-rose-400' : 'border-slate-300'"
                                class="w-full rounded-lg text-xs font-semibold"
                                required
                            >
                                <option value="Assam">Assam</option>
                                <option value="Arunachal Pradesh">Arunachal Pradesh</option>
                                <option value="Meghalaya">Meghalaya</option>
                                <option value="Manipur">Manipur</option>
                                <option value="Mizoram">Mizoram</option>
                                <option value="Nagaland">Nagaland</option>
                                <option value="Sikkim">Sikkim</option>
                                <option value="Tripura">Tripura</option>
                                <option value="West Bengal">West Bengal</option>
                            </select>
                            <InputError :message="manualForm.errors.state" class="mt-1" />
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Scheme Title / Description <span class="text-rose-500">*</span></label>
                        <textarea
                            v-model="manualForm.scheme_name"
                            rows="2"
                            :class="manualForm.errors.scheme_name ? 'border-rose-400 ring-1 ring-rose-400' : 'border-slate-300'"
                            class="w-full rounded-lg text-xs"
                            placeholder="Full official title of the flood management / anti-erosion project"
                            required
                        ></textarea>
                        <InputError :message="manualForm.errors.scheme_name" class="mt-1" />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">District / Division</label>
                            <input
                                v-model="manualForm.division"
                                type="text"
                                class="w-full rounded-lg border-slate-300 text-xs"
                                placeholder="e.g. Guwahati East"
                            />
                            <InputError :message="manualForm.errors.division" class="mt-1" />
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">River Basin</label>
                            <input
                                v-model="manualForm.river_basin"
                                type="text"
                                class="w-full rounded-lg border-slate-300 text-xs"
                                placeholder="e.g. Brahmaputra"
                            />
                            <InputError :message="manualForm.errors.river_basin" class="mt-1" />
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Estimated Cost (₹ Lakh) <span class="text-rose-500">*</span></label>
                            <input
                                v-model="manualForm.estimated_cost_lakh"
                                type="number"
                                step="0.01"
                                min="0"
                                :class="manualForm.errors.estimated_cost_lakh ? 'border-rose-400 ring-1 ring-rose-400' : 'border-slate-300'"
                                class="w-full rounded-lg text-xs font-semibold"
                                placeholder="e.g. 608"
                                required
                            />
                            <div v-if="manualForm.sanctioned_amount_cr" class="text-[10px] text-blue-700 font-bold mt-0.5">
                                = ₹{{ manualForm.sanctioned_amount_cr }} Cr (Outlay)
                            </div>
                            <AmountInWords :amount="manualForm.estimated_cost_lakh ? manualForm.estimated_cost_lakh * 100000 : 0" label="Cost in Words" />
                            <InputError :message="manualForm.errors.estimated_cost_lakh" class="mt-1" />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 bg-slate-50 p-3 rounded-xl border border-slate-200">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Funding Ratio (CS % : SS %)</label>
                            <select
                                v-model="manualForm.central_share_pct"
                                class="w-full rounded-lg border-slate-300 text-xs font-semibold bg-white"
                            >
                                <option :value="90">90 : 10 (NE &amp; Himalayan)</option>
                                <option :value="80">80 : 20</option>
                                <option :value="70">70 : 30</option>
                                <option :value="60">60 : 40</option>
                                <option :value="50">50 : 50</option>
                                <option :value="100">100 : 0 (Central Sector)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Plan Period</label>
                            <select
                                v-model="manualForm.plan_period"
                                class="w-full rounded-lg border-slate-300 text-xs font-semibold bg-white"
                            >
                                <option value="XI Plan">XI Plan</option>
                                <option value="XII Plan">XII Plan</option>
                                <option value="Beyond XII Plan">Beyond XII Plan</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Executed Amount (₹ Cr)</label>
                            <input
                                v-model="manualForm.executed_amount_cr"
                                type="number"
                                min="0"
                                step="0.01"
                                class="w-full rounded-lg border-slate-300 text-xs font-semibold bg-white"
                                placeholder="0.00"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 bg-slate-50 p-3 rounded-xl border border-slate-200">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">C.S. Released to Date (₹ Lakh)</label>
                            <input
                                v-model="manualForm.fund_utilised_cs_lakh"
                                type="number"
                                min="0"
                                step="0.01"
                                class="w-full rounded-lg border-slate-300 text-xs font-semibold bg-white"
                                placeholder="0.00"
                            />
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">S. Share Released to Date (₹ Lakh)</label>
                            <input
                                v-model="manualForm.fund_utilised_ss_lakh"
                                type="number"
                                min="0"
                                step="0.01"
                                class="w-full rounded-lg border-slate-300 text-xs font-semibold bg-white"
                                placeholder="0.00"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 bg-slate-50 p-3 rounded-xl border border-slate-200">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Physical Progress (%)</label>
                            <input
                                v-model="manualForm.physical_progress_pct"
                                type="number"
                                min="0"
                                max="100"
                                step="0.1"
                                class="w-full rounded-lg border-slate-300 text-xs font-semibold bg-white"
                                placeholder="0 (Defaults to 0% for new schemes)"
                            />
                            <InputError :message="manualForm.errors.physical_progress_pct" class="mt-1" />
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Execution Status</label>
                            <select
                                v-model="manualForm.physical_status"
                                class="w-full rounded-lg border-slate-300 text-xs font-semibold bg-white"
                            >
                                <option value="Ongoing">Ongoing</option>
                                <option value="Completed">Completed</option>
                                <option value="Delayed">Delayed</option>
                            </select>
                            <InputError :message="manualForm.errors.physical_status" class="mt-1" />
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                        <button
                            type="button"
                            @click="isModalOpen = false"
                            class="px-4 py-2 border border-slate-300 rounded-lg font-semibold text-slate-600 hover:bg-slate-50 transition cursor-pointer"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="manualForm.processing"
                            class="px-5 py-2 bg-[#0F4C9F] hover:bg-[#0c3c7d] text-white font-bold rounded-lg shadow-md hover:shadow-lg transition flex items-center gap-2 disabled:opacity-50 cursor-pointer"
                        >
                            <svg v-if="manualForm.processing" class="w-4 h-4 animate-spin text-white" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <span>{{ manualForm.processing ? 'Saving Scheme...' : 'Save Scheme' }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
@keyframes fadeIn {
    from { opacity: 0; transform: translateY(-4px); }
    to { opacity: 1; transform: translateY(0); }
}
.animate-fade-in {
    animation: fadeIn 0.15s ease-out forwards;
}
</style>
