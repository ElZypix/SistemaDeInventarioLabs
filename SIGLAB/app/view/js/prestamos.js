// view/js/prestamos.js — Préstamos de PCs (completas o una parte) y de mobiliario.

import { api } from './api.js';
import { icono } from './iconos.js';
import { esc, el, toast, abrirModal, confirmar, conCarga, agitar } from './ui.js';
import {
  S, esAdmin, equipoPorId, equiposOrdenados, norm, ubicacionTxt, nombreMob,
  fechaDe, vencido, PARTES_TXT, ESTADOS_MOB, esTipo,
} from './estado.js';
import { combobox } from './combobox.js';

const cont = document.getElementById('prestamos');
let todos = [];            // activos + historial (se pide al servidor al entrar)
let personas = [];
let areas = [];
let pestana = 'activos';   // activos | vencidos | devueltos
let labFiltro = 'todos';
let q = '';
let listo = false;
let irAEquipo = () => {};
let recargar = async () => {};

const TIPOS = { docente: 'Docente', administrativo: 'Administrativo', area: 'Área / Depto.', alumno: 'Alumno', otro: 'Otro' };
const HORAS_DEFECTO = 5;
const labCorto = (l) => l.nombre.replace(/^Laboratorio de /i, '');
const DIAS = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const dos = (n) => String(n).padStart(2, '0');

/** "lun 7 dic, 14:30" (sin el día si es hoy: "hoy, 14:30") */
function fechaTxt(d) {
  if (!d) return '';
  const hoy = new Date();
  const man = new Date(); man.setDate(hoy.getDate() + 1);
  const hora = `${dos(d.getHours())}:${dos(d.getMinutes())}`;
  if (d.toDateString() === hoy.toDateString()) return `hoy, ${hora}`;
  if (d.toDateString() === man.toDateString()) return `mañana, ${hora}`;
  return `${DIAS[d.getDay()]} ${d.getDate()} ${MESES[d.getMonth()]}${d.getFullYear() !== hoy.getFullYear() ? ` ${d.getFullYear()}` : ''}, ${hora}`;
}
/** "en 3 h", "en 2 días", "hace 40 min" */
function relativo(d) {
  const min = Math.round((d - new Date()) / 60000);
  const abs = Math.abs(min);
  const dias = Math.round(abs / 1440);
  const t = abs < 60 ? `${abs} min` : abs < 22 * 60 ? `${Math.round(abs / 60)} h` : `${dias} día${dias === 1 ? '' : 's'}`;
  return min >= 0 ? `en ${t}` : `hace ${t}`;
}
const aInput = (d) => `${d.getFullYear()}-${dos(d.getMonth() + 1)}-${dos(d.getDate())}T${dos(d.getHours())}:${dos(d.getMinutes())}`;

function guardarRespuesta(r) {
  todos = r.prestamos || todos;
  personas = r.personas || personas;
  areas = r.areas || areas;
  S.prestamos = todos.filter((p) => !p.devuelto_en);
  document.dispatchEvent(new CustomEvent('prestamos-cambio'));
  if (document.querySelector('#vista-prestamos.activa')) pintar();
}

export async function mostrarPrestamos(ir, recargarDatos) {
  if (ir) irAEquipo = ir;
  if (recargarDatos) recargar = recargarDatos;
  if (!listo) { prepararEventos(); listo = true; }
  pintar();   // con lo que ya hay (activos), mientras llega el historial
  try {
    guardarRespuesta(await api('ctrl/php/prestamosApi.php?accion=listar'));
  } catch (err) { toast(err.message, 'error'); }
}

export function iconoDeMob(m) {
  if (!m) return 'caja';
  const t = m.tipo.toLocaleLowerCase('es');
  if (t === 'silla') return 'silla';
  if (t === 'mesa' || t === 'escritorio') return 'mesa';
  if (t.startsWith('cable') || t === 'extensión' || t === 'adaptador') return 'cable';
  return 'caja';
}

function iconoArt(a) {
  if (a.mobiliario_id) return iconoDeMob(S.mobiliario.find((x) => x.id === a.mobiliario_id));
  return { completa: 'cpu', monitor: 'monitor', teclado: 'teclado', mouse: 'mouse' }[a.parte] || 'cpu';
}

function pintar() {
  const fuente = todos.length ? todos : S.prestamos;
  const delLab = fuente.filter((p) => labFiltro === 'todos' || p.laboratorio_id === Number(labFiltro));
  const activos = delLab.filter((p) => !p.devuelto_en);
  const venc = activos.filter(vencido);
  const devueltos = delLab.filter((p) => p.devuelto_en);
  const base = pestana === 'activos' ? activos : pestana === 'vencidos' ? venc : devueltos;
  const nq = norm(q);
  const lista = base.filter((p) => !nq || norm(`${p.solicitante} ${p.area || ''} ${TIPOS[p.tipo_solicitante] || ''} ${p.observaciones || ''} ${p.articulos.map((a) => a.descripcion).join(' ')}`).includes(nq));
  if (pestana === 'devueltos') lista.sort((a, b) => (b.devuelto_en || '').localeCompare(a.devuelto_en || ''));
  const admin = esAdmin();

  cont.innerHTML = `
    <div class="matriz-barra">
      <div class="segmentado" id="pr-tab">
        <button data-tab="activos" class="${pestana === 'activos' ? 'sel' : ''}">Prestados <small>${activos.length}</small></button>
        <button data-tab="vencidos" class="${pestana === 'vencidos' ? 'sel' : ''}">Vencidos <small>${venc.length}</small></button>
        <button data-tab="devueltos" class="${pestana === 'devueltos' ? 'sel' : ''}">Devueltos${todos.length ? ` <small>${devueltos.length}</small>` : ''}</button>
      </div>
      <div class="segmentado" id="pr-lab">
        <button data-lab="todos" class="${labFiltro === 'todos' ? 'sel' : ''}">Ambos</button>
        ${S.labs.map((l) => `<button data-lab="${l.id}" class="${String(l.id) === String(labFiltro) ? 'sel' : ''}">${esc(labCorto(l))}</button>`).join('')}
      </div>
      <div class="buscador-mini">${icono('buscar', 'sm')}<input class="input" id="pr-q" placeholder="Buscar persona, área, PC…" value="${esc(q)}"></div>
      <span class="espacio"></span>
      ${admin ? `<button class="btn primario" id="pr-nuevo">${icono('mas', 'sm')} Nuevo préstamo</button>` : ''}
    </div>
    ${lista.length ? `<div class="pr-lista">${lista.map((p) => tarjeta(p, admin)).join('')}</div>`
      : `<div class="panel vacio-msg mob-vacio">${icono('prestamo')}<p>${
        q ? 'Sin resultados con esa búsqueda.'
          : pestana === 'activos' ? `<b>No hay nada prestado.</b>${admin ? '<br>Usa <b>Nuevo préstamo</b> para registrar una PC, un monitor, una silla, etc.' : ''}`
          : pestana === 'vencidos' ? '<b>Ningún préstamo vencido.</b> Todo lo prestado está dentro de su plazo.'
          : 'Aún no hay préstamos devueltos.'}</p></div>`}`;
}

/** Chip del laboratorio: "Desarrollo de Software" / "Telecomunicaciones", cada uno con su color. */
function etiquetaLab(labId) {
  const i = S.labs.findIndex((l) => l.id === labId);
  const l = S.labs[i];
  return l ? `<span class="pr-lab lab-${i % 2 ? 'b' : 'a'}" title="${esc(l.nombre)}">${icono('mapa', 'sm')}${esc(labCorto(l))}</span>` : '';
}

function tarjeta(p, admin) {
  const regreso = fechaDe(p.devolucion_esperada);
  const devuelto = !!p.devuelto_en;
  const ven = vencido(p);
  const clase = devuelto ? 'devuelto' : ven ? 'vencido' : '';
  const plazo = devuelto
    ? `${icono('check', 'sm')} Devuelto ${fechaTxt(fechaDe(p.devuelto_en))}`
    : ven ? `${icono('alerta', 'sm')} Venció ${relativo(regreso)}` : `${icono('reloj', 'sm')} Regresa ${relativo(regreso)}`;
  return `<article class="pr-card ${clase}" data-id="${p.id}">
    <div>
      <div class="pr-quien">${labFiltro === 'todos' ? etiquetaLab(p.laboratorio_id) : ''}<b>${esc(p.solicitante)}</b><span>${esc(TIPOS[p.tipo_solicitante] || '')}${p.area ? ` · ${esc(p.area)}` : ''}${p.contacto ? ` · ${esc(p.contacto)}` : ''}</span></div>
      <div class="pr-arts">${p.articulos.map((a) => {
        const st = a.estado_regreso && a.estado_regreso !== 'bueno' ? ESTADOS_MOB[a.estado_regreso] : null;
        const ok = !devuelto && a.pc_estado === 'ok';
        return `<button type="button" class="pr-art ${st ? `st-${st.color}` : ''} ${ok ? 'ok' : ''}" data-art-eq="${a.equipo_id || ''}" data-art-mob="${a.mobiliario_id || ''}"
          title="${st ? `Regresó: ${st.nombre.toLowerCase()}` : ok ? 'La PC ya tiene otro en su lugar' : a.equipo_id ? 'Ver en el mapa' : 'Ver en Mobiliario'}">${icono(iconoArt(a), 'sm')}${esc(a.descripcion)}${ok ? '<span class="pr-ok">· PC operativa</span>' : ''}</button>`;
      }).join('')}</div>
      ${admin && !devuelto ? botonesOperativa(p) : ''}
    </div>
    <div class="pr-tiempo">
      <span class="pr-plazo">${plazo}</span>
      <span class="pr-meta">Salió ${esc(fechaTxt(fechaDe(p.salida)))}${devuelto ? '' : ` · debe regresar ${esc(fechaTxt(regreso))}`}</span>
      <span class="pr-meta">${p.entrego_por ? `Entregó ${esc(p.entrego_por)}` : ''}${p.recibio_por ? ` · Recibió ${esc(p.recibio_por)}` : ''}</span>
      ${admin ? `<div class="pr-acc">
        ${devuelto ? '' : `<button class="btn sm primario" data-recibir>${icono('check', 'sm')} Recibir</button>`}
        <button class="btn sm" data-editar>${icono('editar', 'sm')} ${devuelto ? 'Editar' : 'Editar / extender'}</button>
      </div>` : ''}
    </div>
    ${p.observaciones || p.obs_devolucion ? `<div class="pr-obs">${p.observaciones ? esc(p.observaciones) : ''}${p.obs_devolucion ? `${p.observaciones ? ' · ' : ''}Al regresar: ${esc(p.obs_devolucion)}` : ''}</div>` : ''}
  </article>`;
}

/**
 * PCs que este préstamo dejó sin servicio y que se pueden volver a poner en marcha
 * (por ejemplo, si consiguieron otro cable o monitor antes de que regrese lo prestado).
 */
function botonesOperativa(p) {
  const pcs = new Map();
  for (const a of p.articulos) {
    if (!a.equipo_afectado_id || a.parte === 'completa' || (a.pc_estado !== 'rojo' && a.pc_estado !== 'ambar')) continue;
    const e = equipoPorId(a.equipo_afectado_id);
    if (e) pcs.set(e.id, e);
  }
  if (!pcs.size) return '';
  return `<div class="pr-pc-op">${[...pcs.values()].map((e) => `<button type="button" class="btn sm" data-operativa="${e.id}"
    title="Consiguieron con qué reponerlo: la PC vuelve a funcionar aunque lo prestado no haya regresado">${icono('check', 'sm')} ${esc(e.numero)} ya está operativa</button>`).join('')}</div>`;
}

async function hacerOperativa(p, eqId) {
  const e = equipoPorId(eqId);
  const que = p.articulos.filter((a) => a.equipo_afectado_id === eqId && a.pc_estado !== 'ok').map((a) => a.descripcion.replace(/ de \S+$/, '')).join(', ');
  const ok = await confirmar({
    titulo: `¿${e.numero} ya está operativa?`,
    mensaje: `Úsalo si consiguieron otro ${esc(que.toLowerCase())} para ${esc(e.numero)} antes de que regrese lo prestado. `
      + `${esc(e.numero)} queda <b>Operativa</b>, pero sigue indicando que su ${esc(que.toLowerCase())} está prestado a ${esc(p.solicitante)} (con reemplazo). `
      + `El préstamo sigue activo; al recibirlo, la PC vuelve al estado que tenía antes.`,
    aceptar: 'Sí, ya está operativa',
  });
  if (!ok) return;
  try {
    const r = await api('ctrl/php/prestamosApi.php?accion=operativa', { body: { id: p.id, equipo_id: eqId } });
    guardarRespuesta(r); toast(r.mensaje);
    await recargar();
  } catch (err) { toast(err.message, 'error'); }
}

function prepararEventos() {
  cont.addEventListener('click', (ev) => {
    const t = ev.target;
    const tab = t.closest('[data-tab]'); if (tab) { pestana = tab.dataset.tab; pintar(); return; }
    const lab = t.closest('[data-lab]'); if (lab) { labFiltro = lab.dataset.lab; pintar(); return; }
    if (t.closest('#pr-nuevo')) { nuevo(); return; }
    const art = t.closest('.pr-art');
    if (art) {
      const e = equipoPorId(Number(art.dataset.artEq));
      if (e) irAEquipo(e);
      else if (art.dataset.artMob) document.querySelector('.nav-item[data-vista="mobiliario"]')?.click();
      return;
    }
    const card = t.closest('.pr-card');
    if (!card) return;
    const p = todos.find((x) => x.id === Number(card.dataset.id)) || S.prestamos.find((x) => x.id === Number(card.dataset.id));
    if (!p) return;
    const op = t.closest('[data-operativa]');
    if (op) { hacerOperativa(p, Number(op.dataset.operativa)); return; }
    if (t.closest('[data-recibir]')) recibir(p);
    else if (t.closest('[data-editar]')) editar(p);
  });
  cont.addEventListener('input', (ev) => {
    if (ev.target.id !== 'pr-q') return;
    q = ev.target.value;
    const pos = ev.target.selectionStart;
    pintar();
    const i = document.getElementById('pr-q'); i.focus(); i.setSelectionRange(pos, pos);
  });
}

/* ------------------------------------------------------------------ */
/*  Campos comunes: solicitante y fecha de regreso                     */
/* ------------------------------------------------------------------ */

function camposSolicitante(p) {
  return `
    <div class="campo"><label for="pr-sol">¿Quién se lo lleva?</label>
      <input class="input" id="pr-sol" list="pr-personas" maxlength="120" value="${esc(p?.solicitante || '')}" placeholder="Nombre completo" autocomplete="off">
      <datalist id="pr-personas">${personas.map((x) => `<option value="${esc(x.nombre)}">${esc([TIPOS[x.tipo], x.area].filter(Boolean).join(' · '))}</option>`).join('')}</datalist></div>
    <div class="campo"><span class="etiqueta">Es</span>
      <div class="segmentado" id="pr-tipo">${Object.entries(TIPOS).map(([k, v]) => `<button type="button" data-t="${k}">${v}</button>`).join('')}</div></div>
    <div class="grid-2">
      <div class="campo"><label for="pr-area">Área o departamento <span class="ayuda" style="font-weight:500">(opcional)</span></label>
        <input class="input" id="pr-area" list="pr-areas" maxlength="120" value="${esc(p?.area || '')}" placeholder="Ej. Sistemas, Vinculación" autocomplete="off">
        <datalist id="pr-areas">${areas.map((a) => `<option value="${esc(a)}">`).join('')}</datalist></div>
      <div class="campo"><label for="pr-cont">Contacto <span class="ayuda" style="font-weight:500">(opcional)</span></label>
        <input class="input" id="pr-cont" maxlength="80" value="${esc(p?.contacto || '')}" placeholder="Teléfono, extensión o correo"></div>
    </div>`;
}

/** Botones de plazo + fecha exacta. Devuelve { leer() } con la fecha elegida. */
function campoRegreso(cuerpo, desde, inicial) {
  const caja = cuerpo.querySelector('#pr-regreso-caja');
  caja.innerHTML = `
    <span class="etiqueta">¿Cuándo regresa?</span>
    <div class="segmentado pr-duracion" id="pr-dur">
      <button type="button" data-h="5">5 horas</button>
      <button type="button" data-h="fin">Fin del día</button>
      <button type="button" data-h="24">1 día</button>
      <button type="button" data-h="72">3 días</button>
      <button type="button" data-h="168">1 semana</button>
    </div>
    <div class="grid-2" style="align-items:end;margin-top:8px">
      <input class="input" type="datetime-local" id="pr-fecha">
      <span class="pr-regreso" id="pr-regreso-txt"></span>
    </div>`;
  const inp = caja.querySelector('#pr-fecha');
  const txt = caja.querySelector('#pr-regreso-txt');
  const pintarTxt = () => {
    const d = new Date(inp.value);
    txt.innerHTML = Number.isNaN(d.getTime()) ? '' : `Regresa <b>${esc(fechaTxt(d))}</b> (${relativo(d)})`;
    caja.querySelectorAll('#pr-dur button').forEach((b) => b.classList.toggle('sel', b.dataset.sel === inp.value));
  };
  const calcular = (h) => {
    const base = new Date(desde);
    if (h === 'fin') {
      const d = new Date(); d.setHours(20, 0, 0, 0);
      if (d <= new Date()) d.setDate(d.getDate() + 1);
      return d;
    }
    return new Date(base.getTime() + Number(h) * 3600000);
  };
  caja.querySelectorAll('#pr-dur button').forEach((b) => { b.dataset.sel = aInput(calcular(b.dataset.h)); });
  caja.querySelector('#pr-dur').addEventListener('click', (e) => {
    const b = e.target.closest('button'); if (!b) return;
    inp.value = b.dataset.sel; pintarTxt();
  });
  inp.addEventListener('input', pintarTxt);
  inp.value = aInput(inicial);
  pintarTxt();
  return { leer: () => inp.value };
}

function enlazarSolicitante(cuerpo, tipoInicial) {
  let tipo = tipoInicial || 'docente';
  const pintarTipo = () => cuerpo.querySelectorAll('#pr-tipo button').forEach((b) => b.classList.toggle('sel', b.dataset.t === tipo));
  cuerpo.querySelector('#pr-tipo').addEventListener('click', (e) => { const b = e.target.closest('button'); if (!b) return; tipo = b.dataset.t; pintarTipo(); });
  pintarTipo();
  // Al elegir a alguien que ya pidió antes, se llenan sus datos.
  cuerpo.querySelector('#pr-sol').addEventListener('change', (e) => {
    const x = personas.find((pp) => norm(pp.nombre) === norm(e.target.value));
    if (!x) return;
    tipo = x.tipo || tipo; pintarTipo();
    if (x.area && !cuerpo.querySelector('#pr-area').value) cuerpo.querySelector('#pr-area').value = x.area;
    if (x.contacto && !cuerpo.querySelector('#pr-cont').value) cuerpo.querySelector('#pr-cont').value = x.contacto;
  });
  return () => ({
    solicitante: cuerpo.querySelector('#pr-sol').value, tipo_solicitante: tipo,
    area: cuerpo.querySelector('#pr-area').value, contacto: cuerpo.querySelector('#pr-cont').value,
  });
}

/* ------------------------------------------------------------------ */
/*  Nuevo préstamo                                                     */
/* ------------------------------------------------------------------ */

/** Qué partes de la PC ya están prestadas (para no ofrecerlas). */
function partesPrestadas(eqId) {
  const s = new Set();
  S.prestamos.forEach((p) => p.articulos.forEach((a) => { if (a.equipo_id === eqId) s.add(a.parte); }));
  return s;
}
const mobPrestado = (id) => S.prestamos.some((p) => p.articulos.some((a) => a.mobiliario_id === id));

export function nuevo(preseleccion = null) {
  let lab = labFiltro === 'todos' ? S.labId : Number(labFiltro);
  if (preseleccion?.laboratorio_id) lab = preseleccion.laboratorio_id;
  const sel = [];   // { equipo_id, parte } | { mobiliario_id }
  if (preseleccion?.articulo) sel.push(preseleccion.articulo);

  const cuerpo = el(`<div style="display:contents">
    <div class="campo"><span class="etiqueta">Laboratorio</span>
      <div class="segmentado" id="pr-lab-m">${S.labs.map((l) => `<button type="button" data-lab="${l.id}">${esc(labCorto(l))}</button>`).join('')}</div></div>
    <div class="campo"><span class="etiqueta">¿Qué se presta?</span>
      <div id="pr-agregar"></div>
      <div class="pr-sel" id="pr-sel"></div></div>
    ${camposSolicitante(null)}
    <div class="campo" id="pr-regreso-caja"></div>
    <div class="campo"><label for="pr-obs">Observaciones <span class="ayuda" style="font-weight:500">(opcional)</span></label>
      <input class="input" id="pr-obs" maxlength="255" placeholder="Ej. Para la práctica de redes en el aula 12"></div>
  </div>`);
  const $ = (s) => cuerpo.querySelector(s);
  const pie = el(`<div style="display:contents"><span class="espacio"></span><button class="btn" data-c>Cancelar</button>
    <button class="btn primario" data-ok>${icono('check', 'sm')} Registrar préstamo</button></div>`);
  const md = abrirModal({ titulo: 'Nuevo préstamo', cuerpo, pie, ancho: 620 });

  const leerSolicitante = enlazarSolicitante(cuerpo, 'docente');
  const regreso = campoRegreso(cuerpo, new Date(), new Date(Date.now() + HORAS_DEFECTO * 3600000));

  function opciones() {
    const pcs = equiposOrdenados(lab).map((e) => {
      const ya = partesPrestadas(e.id);
      const enLista = sel.some((s) => s.equipo_id === e.id);
      if (ya.has('completa') || enLista || ya.size >= 3) return null;
      return { valor: `e${e.id}`, texto: e.numero, grupo: 'PCs', icono: 'cpu',
        sub: ya.size ? `prestado: ${[...ya].map((x) => PARTES_TXT[x].toLowerCase()).join(', ')}` : ubicacionTxt(e) };
    }).filter(Boolean);
    const muebles = S.mobiliario.filter((m) => m.laboratorio_id === lab && !mobPrestado(m.id) && !sel.some((s) => s.mobiliario_id === m.id))
      .sort((a, b) => a.tipo.localeCompare(b.tipo, 'es') || (a.num_inventario || '').localeCompare(b.num_inventario || '', 'es', { numeric: true }))
      .map((m) => {
        const pcs = m.equipos.map((id) => equipoPorId(id)?.numero).filter(Boolean);
        return { valor: `m${m.id}`, texto: nombreMob(m), grupo: m.tipo,
          icono: iconoDeMob(m),
          sub: [pcs.length ? pcs.join(', ') : '', m.estado !== 'bueno' ? ESTADOS_MOB[m.estado]?.nombre : ''].filter(Boolean).join(' · ') };
      });
    return [...pcs, ...muebles];
  }
  const PARTES_ORDEN = ['completa', 'monitor', 'teclado', 'mouse'];
  /** PC más reciente de la lista (para proponerla como dueña de un cable, por ejemplo). */
  const ultimaPC = () => [...sel].reverse().find((s) => s.equipo_id)?.equipo_id || null;
  const agregado = () => { cbAgregar.set(''); pintarSel(); requestAnimationFrame(() => cbAgregar.foco(true)); };
  const cbAgregar = combobox({
    placeholder: 'Agregar PC, monitor, cable, silla…', valor: '', opciones,
    otro: { texto: 'Otro artículo (no está en la lista)…', placeholder: 'Ej. Cable HDMI, Adaptador VGA', alAgregar: async (t) => {
      const tipo = t.trim().replace(/\s+/g, ' ');
      if (!tipo) return null;
      const pc = ultimaPC();
      sel.push({ nuevo: { tipo: tipo.charAt(0).toLocaleUpperCase('es') + tipo.slice(1) }, asociado: true, equipo_afectado_id: pc, pc_estado: 'rojo' });
      agregado();
      return '';   // cierra el formulario sin elegir nada en el buscador
    } },
    alElegir: (v) => {
      if (!v) return;
      if (v[0] === 'e') {
        const id = Number(v.slice(1));
        const ya = partesPrestadas(id);
        sel.push({ equipo_id: id, parte: ya.size ? PARTES_ORDEN.find((x) => x !== 'completa' && !ya.has(x)) : 'completa', asociado: true, pc_estado: 'rojo' });
      } else {
        const m = S.mobiliario.find((x) => x.id === Number(v.slice(1)));
        // Si el artículo ya está ligado a una PC, la casilla va marcada con esa PC.
        sel.push({ mobiliario_id: m.id, asociado: m.equipos.length > 0, equipo_afectado_id: m.equipos[0] || ultimaPC(), pc_estado: esTipo(m, 'Silla') || esTipo(m, 'Mesa') ? 'ambar' : 'rojo' });
      }
      agregado();
    },
  });
  $('#pr-agregar').append(cbAgregar.el);

  /** Casilla "Pertenece a una PC" y cómo queda esa PC mientras está prestado. */
  function filaPC(s) {
    const pcFija = !!s.equipo_id;
    const opcionesPC = equiposOrdenados(lab).map((e) => `<option value="${e.id}" ${e.id === s.equipo_afectado_id ? 'selected' : ''}>${esc(e.numero)}</option>`).join('');
    return `<div class="pr-sel-pc">
      ${pcFija ? `<span class="pr-check">${icono('cpu', 'sm')}<span>Es de ${esc(equipoPorId(s.equipo_id)?.numero || '')}</span></span>`
        : `<label class="pr-check"><input type="checkbox" data-asoc ${s.asociado ? 'checked' : ''}><span>Pertenece a una PC</span></label>`}
      ${s.asociado ? `${pcFija ? '' : `<select class="select sm" data-pc><option value="">Elige la PC…</option>${opcionesPC}</select>`}
        <span class="pr-sel-flecha">→ la PC queda</span>
        <select class="select sm pr-pcest st-${s.pc_estado === 'ambar' ? 'ambar' : 'rojo'}" data-pcest>
          <option value="rojo" ${s.pc_estado !== 'ambar' ? 'selected' : ''}>Fuera de servicio</option>
          <option value="ambar" ${s.pc_estado === 'ambar' ? 'selected' : ''}>Detalle menor</option>
        </select>`
      : '<span class="ayuda">Prestado sin asociar a una PC</span>'}
    </div>`;
  }
  function pintarSel() {
    $('#pr-sel').innerHTML = sel.map((s, i) => {
      let cab;
      if (s.nuevo) {
        cab = `<span class="pr-sel-nombre">${icono('mas', 'sm')}${esc(s.nuevo.tipo)} <small class="pr-nuevo">nuevo en el inventario</small></span><span></span>`;
      } else if (s.mobiliario_id) {
        const m = S.mobiliario.find((x) => x.id === s.mobiliario_id);
        cab = `<span class="pr-sel-nombre">${icono(iconoDeMob(m), 'sm')}${esc(m ? nombreMob(m) : '')}</span><span></span>`;
      } else {
        const e = equipoPorId(s.equipo_id);
        const ya = partesPrestadas(s.equipo_id);
        cab = `<span class="pr-sel-nombre">${icono('cpu', 'sm')}${esc(e?.numero || '')}</span>
          <div class="segmentado">${PARTES_ORDEN.map((x) => `<button type="button" data-parte="${x}" class="${s.parte === x ? 'sel' : ''}"
            ${(x === 'completa' && ya.size) || ya.has(x) ? 'disabled title="Ya está prestado"' : ''}>${x === 'completa' ? 'Completa' : PARTES_TXT[x]}</button>`).join('')}</div>`;
      }
      return `<div class="pr-sel-item" data-i="${i}">
        <div class="pr-sel-fila">${cab}<button class="btn sm icon fantasma" type="button" data-quitar title="Quitar">${icono('x', 'sm')}</button></div>
        ${filaPC(s)}
      </div>`;
    }).join('');
  }
  $('#pr-sel').addEventListener('click', (e) => {
    const fila = e.target.closest('.pr-sel-item'); if (!fila) return;
    const i = Number(fila.dataset.i);
    if (e.target.closest('[data-quitar]')) { sel.splice(i, 1); pintarSel(); return; }
    const b = e.target.closest('[data-parte]');
    if (b && !b.disabled) { sel[i].parte = b.dataset.parte; pintarSel(); }
  });
  $('#pr-sel').addEventListener('change', (e) => {
    const fila = e.target.closest('.pr-sel-item'); if (!fila) return;
    const s = sel[Number(fila.dataset.i)];
    if (e.target.matches('[data-asoc]')) { s.asociado = e.target.checked; if (s.asociado && !s.equipo_id && !s.equipo_afectado_id) s.equipo_afectado_id = ultimaPC(); pintarSel(); }
    else if (e.target.matches('[data-pc]')) s.equipo_afectado_id = Number(e.target.value) || null;
    else if (e.target.matches('[data-pcest]')) { s.pc_estado = e.target.value; e.target.className = `select sm pr-pcest st-${s.pc_estado}`; }
  });
  const pintarLab = () => $('#pr-lab-m').querySelectorAll('button').forEach((b) => b.classList.toggle('sel', Number(b.dataset.lab) === lab));
  $('#pr-lab-m').addEventListener('click', (e) => {
    const b = e.target.closest('button'); if (!b || Number(b.dataset.lab) === lab) return;
    lab = Number(b.dataset.lab); sel.length = 0; pintarLab(); pintarSel();
  });
  pintarLab(); pintarSel();
  requestAnimationFrame(() => (sel.length ? $('#pr-sol').focus() : cbAgregar.foco()));

  pie.querySelector('[data-c]').onclick = () => md.cerrar();
  const ok = pie.querySelector('[data-ok]');
  ok.onclick = () => conCarga(ok, async () => {
    if (!sel.length) { toast('Agrega al menos un artículo.', 'error'); agitar(md.modal); return; }
    const sinPC = sel.find((s) => s.asociado && !s.equipo_id && !s.equipo_afectado_id);
    if (sinPC) { toast('Elige a qué PC pertenece cada artículo, o desmarca «Pertenece a una PC».', 'error'); agitar(md.modal); return; }
    try {
      const r = await api('ctrl/php/prestamosApi.php?accion=crear', { body: {
        laboratorio_id: lab, ...leerSolicitante(), devolucion_esperada: regreso.leer(), observaciones: $('#pr-obs').value, articulos: sel,
      } });
      md.cerrar();
      pestana = 'activos';
      guardarRespuesta(r);
      if (r.cambio_inventario) await recargar();
      toast(r.mensaje);
    } catch (err) { toast(err.message, 'error'); agitar(md.modal); }
  });
}

/* ------------------------------------------------------------------ */
/*  Editar / extender                                                  */
/* ------------------------------------------------------------------ */

function editar(p) {
  const devuelto = !!p.devuelto_en;
  const cuerpo = el(`<div style="display:contents">
    <div class="pr-arts" style="margin:0">${p.articulos.map((a) => `<span class="pr-art">${icono(iconoArt(a), 'sm')}${esc(a.descripcion)}</span>`).join('')}</div>
    ${camposSolicitante(p)}
    ${devuelto ? '' : '<div class="campo" id="pr-regreso-caja"></div>'}
    <div class="campo"><label for="pr-obs">Observaciones</label>
      <input class="input" id="pr-obs" maxlength="255" value="${esc(p.observaciones || '')}"></div>
  </div>`);
  const pie = el(`<div style="display:contents">
    <button class="btn fantasma peligro" type="button" data-borrar>${icono('basura', 'sm')} Eliminar</button>
    <span class="espacio"></span><button class="btn" data-c>Cancelar</button>
    <button class="btn primario" data-ok>${icono('check', 'sm')} Guardar</button></div>`);
  const md = abrirModal({ titulo: devuelto ? 'Editar préstamo' : 'Editar o extender préstamo', cuerpo, pie, ancho: 600 });
  const leerSolicitante = enlazarSolicitante(cuerpo, p.tipo_solicitante);
  // Los botones de plazo cuentan desde la fecha de regreso actual (para extender), o desde ahora si ya venció.
  const actual = fechaDe(p.devolucion_esperada);
  const regreso = devuelto ? null : campoRegreso(cuerpo, actual > new Date() ? actual : new Date(), actual);

  pie.querySelector('[data-c]').onclick = () => md.cerrar();
  pie.querySelector('[data-borrar]').onclick = async () => {
    if (!await confirmar({ titulo: 'Eliminar préstamo', mensaje: `¿Eliminar el préstamo a <b>${esc(p.solicitante)}</b>? Úsalo solo si se registró por error${devuelto ? '' : '; si ya regresó, mejor usa <b>Recibir</b>'}.`, aceptar: 'Eliminar', peligro: true })) return;
    try {
      const r = await api('ctrl/php/prestamosApi.php?accion=eliminar', { body: { id: p.id } });
      md.cerrar(); guardarRespuesta(r); toast(r.mensaje);
      await recargar();
    } catch (err) { toast(err.message, 'error'); }
  };
  const ok = pie.querySelector('[data-ok]');
  ok.onclick = () => conCarga(ok, async () => {
    try {
      const r = await api('ctrl/php/prestamosApi.php?accion=editar', { body: {
        id: p.id, ...leerSolicitante(), observaciones: cuerpo.querySelector('#pr-obs').value,
        devolucion_esperada: regreso ? regreso.leer() : p.devolucion_esperada,
      } });
      md.cerrar(); guardarRespuesta(r); toast(r.mensaje);
    } catch (err) { toast(err.message, 'error'); agitar(md.modal); }
  });
}

/* ------------------------------------------------------------------ */
/*  Recibir                                                            */
/* ------------------------------------------------------------------ */

function recibir(p) {
  const estados = Object.fromEntries(p.articulos.map((a) => [a.id, 'bueno']));
  const cuerpo = el(`<div style="display:contents">
    <div class="pr-quien">${etiquetaLab(p.laboratorio_id)}</div>
    <p style="margin:0;color:var(--texto-2)">Lo que prestó <b>${esc(p.solicitante)}</b>. Marca cómo regresó cada cosa:
      <b>Bueno</b>: la PC vuelve a como estaba · <b>Regular</b>: queda con detalle menor · <b>Dañado</b>: queda fuera de servicio.
      Lo que no regrese bien se agrega a <b>Pendientes</b>.</p>
    <div>${p.articulos.map((a) => `<div class="pr-recibir-fila" data-art="${a.id}">
      <span class="pr-sel-nombre">${icono(iconoArt(a), 'sm')}${esc(a.descripcion)}</span>
      <div class="segmentado">${Object.entries(ESTADOS_MOB).map(([k, v]) => `<button type="button" data-v="${k}" class="${k === 'bueno' ? 'sel' : ''}"><i class="punto st-${v.color}"></i>${v.nombre}</button>`).join('')}</div>
    </div>`).join('')}</div>
    <div class="campo"><label for="pr-obs-dev">Observaciones <span class="ayuda" style="font-weight:500">(opcional)</span></label>
      <input class="input" id="pr-obs-dev" maxlength="255" placeholder="Ej. El monitor trae la pantalla rayada"></div>
  </div>`);
  cuerpo.addEventListener('click', (e) => {
    const b = e.target.closest('[data-v]'); if (!b) return;
    const fila = b.closest('[data-art]');
    estados[fila.dataset.art] = b.dataset.v;
    fila.querySelectorAll('[data-v]').forEach((x) => x.classList.toggle('sel', x === b));
  });
  const pie = el(`<div style="display:contents"><span class="espacio"></span><button class="btn" data-c>Cancelar</button>
    <button class="btn primario" data-ok>${icono('check', 'sm')} Recibir</button></div>`);
  const md = abrirModal({ titulo: 'Recibir préstamo', cuerpo, pie, ancho: 600 });
  pie.querySelector('[data-c]').onclick = () => md.cerrar();
  const ok = pie.querySelector('[data-ok]');
  requestAnimationFrame(() => ok.focus());
  ok.onclick = () => conCarga(ok, async () => {
    try {
      const r = await api('ctrl/php/prestamosApi.php?accion=recibir', { body: { id: p.id, estados, obs: cuerpo.querySelector('#pr-obs-dev').value } });
      md.cerrar();
      guardarRespuesta(r);
      if (r.cambio_inventario) await recargar();
      toast(r.mensaje, 'ok', { duracion: 4500 });
    } catch (err) { toast(err.message, 'error'); agitar(md.modal); }
  });
}

/** Para la ficha de la PC: "Prestar esta PC". */
export function prestarEquipo(e) {
  nuevo({ laboratorio_id: e.laboratorio_id, articulo: { equipo_id: e.id, parte: 'completa' } });
}
