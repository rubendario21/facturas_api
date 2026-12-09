<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { api } from '../../api';
import { fmtDate, fmtMoney } from '../../format';
import type { IncomeReport } from '../../types';
import StatusBadge from '../../components/StatusBadge.vue';

// Informe de ingresos: lo que debería entrar a la cuenta este mes, la estimación
// del próximo y lo recibido en los últimos 12 meses.
const data = ref<IncomeReport | null>(null);
const error = ref('');
onMounted(async () => {
    try {
        data.value = await api<IncomeReport>('GET', '/platform/income');
    } catch (e) {
        error.value = (e as Error).message;
    }
});

function monthDate(month: string): Date {
    const [y, m] = month.split('-').map(Number);
    return new Date(y, m - 1, 1);
}
const longMonth = (m: string) => monthDate(m).toLocaleDateString('es-CO', { month: 'long', year: 'numeric' });
const shortMonth = (m: string) => monthDate(m).toLocaleDateString('es-CO', { month: 'short' }).replace('.', '');
const lastDay = (m: string) => `${m}-${new Date(monthDate(m).getFullYear(), monthDate(m).getMonth() + 1, 0).getDate()}`;
const compact = new Intl.NumberFormat('es-CO', { notation: 'compact', maximumFractionDigits: 1 });

const current = computed(() => data.value!.current);
const progress = computed(() => (current.value.expected > 0 ? Math.round((current.value.received / current.value.expected) * 100) : 0));

/** Columnas: 12 meses recibidos; el actual suma lo que falta y el próximo es estimado. */
const columns = computed(() => [
    ...data.value!.months.map((m) => ({
        ...m, pending: m.month === current.value.month ? current.value.expected - current.value.received : 0,
    })),
    { month: data.value!.next.month, received: 0, count: 0, pending: data.value!.next.expected },
]);
/** Tope del eje: un número redondo que se divide en 4. */
const top = computed(() => {
    const max = Math.max(...columns.value.map((c) => c.received + c.pending));
    if (max <= 0) return 4;
    const unit = 10 ** Math.floor(Math.log10(max / 4));
    return 4 * unit * ([1, 2, 2.5, 5].find((n) => n * unit * 4 >= max) ?? 10);
});
const ticks = computed(() => [4, 3, 2, 1, 0].map((n) => (top.value / 4) * n));
const height = (v: number) => `${(v / top.value) * 100}%`;
const describe = (c: { month: string; received: number; pending: number }) =>
    `${longMonth(c.month)}: recibido ${fmtMoney(c.received)}${c.pending ? `, por recibir ${fmtMoney(c.pending)}` : ''}`;
</script>

<template>
    <div class="space-y-6">
        <div>
            <h1 class="text-2xl font-bold text-ink">Informe de ingresos</h1>
            <p class="text-sm text-muted">Cuánto dinero de suscripciones ha entrado y cuánto deberías recibir.</p>
        </div>
        <p v-if="error" class="card text-overdue">{{ error }}</p>

        <template v-if="data">
            <section class="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <div class="card space-y-5">
                    <div>
                        <p class="label">Deberías recibir en {{ longMonth(current.month) }}</p>
                        <p class="break-words text-4xl font-bold text-ink sm:text-5xl">{{ fmtMoney(current.expected) }}</p>
                    </div>
                    <div>
                        <div class="h-2 overflow-hidden rounded-full bg-line" role="progressbar" :aria-valuenow="progress"
                            aria-valuemin="0" aria-valuemax="100" aria-label="Recibido del total esperado">
                            <div class="h-full rounded-full bg-chart-1" :style="{ width: `${progress}%` }"></div>
                        </div>
                        <p class="mt-1.5 text-xs text-muted">Ya recibiste el {{ progress }} %</p>
                    </div>
                    <dl class="grid gap-4 sm:grid-cols-3">
                        <div><dt class="text-sm text-muted">Ya recibido</dt>
                            <dd class="text-xl font-bold">{{ fmtMoney(current.received) }}</dd>
                            <dd class="text-xs text-muted">Pagos aprobados: {{ current.received_count }}</dd></div>
                        <div><dt class="text-sm text-muted">En revisión</dt>
                            <dd class="text-xl font-bold">{{ fmtMoney(current.in_review) }}</dd>
                            <dd class="text-xs text-muted">Comprobantes por aprobar: {{ current.in_review_count }}</dd></div>
                        <div><dt class="text-sm text-muted">Por cobrar</dt>
                            <dd class="text-xl font-bold">{{ fmtMoney(current.to_collect) }}</dd>
                            <dd class="text-xs text-muted">Renovaciones de este mes: {{ current.due.length }}</dd></div>
                    </dl>
                </div>
                <div class="card">
                    <p class="label">Estimado para {{ longMonth(data.next.month) }}</p>
                    <p class="break-words text-2xl font-bold text-ink">{{ fmtMoney(data.next.expected) }}</p>
                    <p class="mt-1 text-sm text-muted">Negocios que renovarían: {{ data.next.count }}</p>
                    <p class="mt-4 text-xs text-muted">Son estimaciones: suponen que cada negocio renueva su plan actual, con sus descuentos.
                        No cuentan los exentos, los desactivados, los clientes nuevos sin pagar ni los que vencieron en meses anteriores.</p>
                </div>
            </section>

            <section class="card">
                <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-semibold text-ink">Ingresos por mes</h2>
                    <ul class="flex gap-4 text-sm text-muted">
                        <li class="flex items-center gap-2"><span class="size-3 rounded-sm bg-chart-1"></span>Recibido</li>
                        <li class="flex items-center gap-2"><span class="size-3 rounded-sm bg-chart-2"></span>Por recibir</li>
                    </ul>
                </div>
                <div class="flex gap-2">
                    <div class="relative h-52 w-12 shrink-0 text-right text-xs tabular-nums text-muted" aria-hidden="true">
                        <span v-for="(t, i) in ticks" :key="i" class="absolute right-0 -translate-y-1/2 whitespace-nowrap"
                            :style="{ top: `${i * 25}%` }">{{ compact.format(t) }}</span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="relative h-52">
                            <div v-for="i in 5" :key="i" class="absolute inset-x-0 h-px bg-line" :style="{ top: `${(i - 1) * 25}%` }"></div>
                            <ul class="absolute inset-0 flex">
                                <li v-for="(c, i) in columns" :key="c.month" tabindex="0" :aria-label="describe(c)"
                                    class="group relative flex flex-1 flex-col items-center justify-end outline-none hover:bg-ink/5 focus-visible:bg-ink/10">
                                    <span v-if="c.pending > 0" class="w-3/5 max-w-6 rounded-t bg-chart-2" :style="{ height: height(c.pending) }"></span>
                                    <span v-if="c.received > 0" class="w-3/5 max-w-6 bg-chart-1"
                                        :class="c.pending > 0 ? 'border-t-2 border-surface' : 'rounded-t'" :style="{ height: height(c.received) }"></span>
                                    <span class="pointer-events-none absolute top-0 z-10 hidden w-max max-w-52 rounded-lg border border-line bg-surface p-2.5 text-xs shadow-lg group-hover:block group-focus-visible:block"
                                        :class="i < 4 ? 'left-0' : i > columns.length - 5 ? 'right-0' : ''" aria-hidden="true">
                                        <strong class="block">{{ longMonth(c.month) }}</strong>
                                        <span v-if="i < columns.length - 1" class="block">Recibido: {{ fmtMoney(c.received) }}</span>
                                        <span v-if="i >= columns.length - 2" class="block">Por recibir: {{ fmtMoney(c.pending) }}</span>
                                    </span>
                                </li>
                            </ul>
                        </div>
                        <div class="mt-2 flex text-center text-xs text-muted" aria-hidden="true">
                            <span v-for="(c, i) in columns" :key="c.month" class="min-w-0 flex-1"
                                :class="[c.month === current.month ? 'font-bold text-ink' : '', i % 2 === 0 ? 'max-sm:invisible' : '']">{{ shortMonth(c.month) }}</span>
                        </div>
                    </div>
                </div>
            </section>

            <div class="grid items-start gap-6 lg:grid-cols-2">
                <section class="card">
                    <h2 class="font-semibold text-ink">Por cobrar este mes</h2>
                    <ul class="mt-2 divide-y divide-line">
                        <li v-for="d in current.due" :key="d.business_id" class="flex items-center justify-between gap-3 py-3 text-sm">
                            <div class="min-w-0">
                                <RouterLink :to="{ path: '/plataforma/pagos', query: { negocio: d.business_id } }"
                                    class="break-words font-semibold text-ink hover:underline">{{ d.business_name }}</RouterLink>
                                <p class="text-xs text-muted">{{ d.plan_label }} · vence el {{ fmtDate(d.due_on) }}</p>
                            </div>
                            <div class="shrink-0 space-y-1 text-right">
                                <p class="font-semibold tabular-nums">{{ fmtMoney(d.amount) }}</p>
                                <StatusBadge :status="d.status" />
                            </div>
                        </li>
                        <li v-if="!current.due.length" class="py-4 text-sm text-muted">Nadie más tiene que renovar este mes.</li>
                    </ul>
                </section>
                <section class="card">
                    <h2 class="font-semibold text-ink">Recibido por mes</h2>
                    <table class="mt-2 w-full text-sm">
                        <thead>
                            <tr class="border-b border-line text-left text-xs text-muted">
                                <th class="py-2 font-semibold">Mes</th>
                                <th class="py-2 text-right font-semibold">Pagos</th>
                                <th class="py-2 text-right font-semibold">Recibido</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="m in [...data.months].reverse()" :key="m.month">
                                <td class="py-2.5">
                                    <RouterLink v-if="m.count" class="font-medium text-ink hover:underline"
                                        :to="{ path: '/plataforma/pagos', query: { desde: `${m.month}-01`, hasta: lastDay(m.month) } }">{{ longMonth(m.month) }}</RouterLink>
                                    <span v-else class="text-muted">{{ longMonth(m.month) }}</span>
                                </td>
                                <td class="py-2.5 text-right tabular-nums">{{ m.count }}</td>
                                <td class="py-2.5 text-right font-semibold tabular-nums">{{ fmtMoney(m.received) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="mt-3 text-xs text-muted">Cada pago cuenta en el mes en que se envió el comprobante.</p>
                </section>
            </div>
        </template>
    </div>
</template>
