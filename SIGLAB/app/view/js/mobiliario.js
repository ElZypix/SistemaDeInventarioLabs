// view/js/mobiliario.js — Mobiliario de los laboratorios (sillas, mesas, escritorios…) y su relación con las PCs.

import { api } from './api.js';
import { icono } from './iconos.js';
import { esc, el, toast, abrirModal, confirmar, conCarga, agitar } from './ui.js';
import { S, esAdmin, ESTADOS_MOB, esTipo, nombreMob, equipoPorId, labPorId, lugarPorId, equiposOrdenados, norm, fechaCorta, ubicacionTxt, prestamoDeMob, vencido } from './estado.js';
import { combobox, multiCombo } from './combobox.js';

const cont = document.getElementById('mobiliario');
let labFiltro = null;      // id del laboratorio, o 'todos'
let tipoFiltro = '';       // '' = todos
let estadoFiltro = '';     // '' | bueno | regular | danado | sinpc
let q = '';
let listo = false;
let irAEquipo = () => {};
let alCambiarFuera = () => {};

const labCorto = (l) => l.nombre.replace(/^Laboratorio de /i, '');
const exclusivo = (tipo) => (tipo || '').toLocaleLowerCase('es') === 'silla';

/** Guarda la respuesta del servidor en el estado y repinta lo que dependa del mobiliario. */
export function aplicarRespuesta(r) {
  if (r.mobiliario) S.mobiliario = r.mobiliario;
  if (r.tipos) S.tiposMob = r.tipos;
  if (listo && document.querySelector('#vista-mobiliario.activa')) pintar();
  alCambiarFuera();
}

/** Lo que hay que repintar fuera de esta vista (el mapa) cuando cambia el mobiliario. */
export function alCambiarMobiliario(fn) { alCambiarFuera = fn; }

/** `ir` lleva al mapa resaltando la PC. */
export function mostrarMobiliario(ir) {
  if (ir) irAEquipo = ir;
  if (labFiltro === null) labFiltro = S.labId ?? 'todos';
  if (!listo) { prepararEventos(); listo = true; }
  pintar();
}

/** Orden de las PCs ligadas: como aparecen en el laboratorio. */
function pcsDe(m) {
  return m.equipos.map(equipoPorId).filter(Boolean).sort((a, b) => a.numero.localeCompare(b.numero, 'es', { numeric: true }));
}

function tiposPresentes(items) {
  const orden = S.tiposMob.map((t) => t.toLocaleLowerCase('es'));
  const usados = [...new Set(items.map((m) => m.tipo))];
  return usados.sort((a, b) => {
    const ia = orden.indexOf(a.toLocaleLowerCase('es')); const ib = orden.indexOf(b.toLocaleLowerCase('es'));
    return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib) || a.localeCompare(b, 'es');
  });
}

function pintar() {
  const admin = esAdmin();
  const delLab = S.mobiliario.filter((m) => labFiltro === 'todos' || m.laboratorio_id === Number(labFiltro));
  const nq = norm(q);
  const visibles = delLab.filter((m) => (!tipoFiltro || esTipo(m, tipoFiltro))
    && (!estadoFiltro || (estadoFiltro === 'sinpc' ? !m.equipos.length : m.estado === estadoFiltro))
    && (!nq || norm(`${m.tipo} ${m.num_inventario || ''} ${m.descripcion || ''} ${m.ubicacion || ''} ${m.observaciones || ''} ${pcsDe(m).map((e) => e.numero).join(' ')}`).includes(nq)));

  // Resumen
  const labsVista = labFiltro === 'todos' ? S.labs : S.labs.filter((l) => l.id === Number(labFiltro));
  const pcs = labsVista.reduce((n, l) => n + equiposOrdenados(l.id).length, 0);
  const sillas = delLab.filter((m) => esTipo(m, 'Silla'));
  const pcsConSilla = new Set(sillas.flatMap((m) => m.equipos)).size;
  const danados = delLab.filter((m) => m.estado === 'danado').length;
  const sinEtiqueta = delLab.filter((m) => !m.num_inventario).length;

  const tipos = tiposPresentes(delLab);
  const grupos = tiposPresentes(visibles).map((t) => ({ tipo: t, items: visibles.filter((m) => m.tipo === t) }));

  cont.innerHTML = `
    <div class="matriz-barra">
      <div class="segmentado" id="mb-lab">
        <button data-lab="todos" class="${labFiltro === 'todos' ? 'sel' : ''}">Todos</button>
        ${S.labs.map((l) => `<button data-lab="${l.id}" class="${String(l.id) === String(labFiltro) ? 'sel' : ''}">${esc(labCorto(l))}</button>`).join('')}
      </div>
      <div class="buscador-mini">${icono('buscar', 'sm')}<input class="input" id="mb-q" placeholder="Buscar número, PC, ubicación…" value="${esc(q)}"></div>
      <span class="espacio"></span>
      ${admin ? `<button class="btn" id="mb-generar" title="Registra una silla para cada PC y una mesa por cada 2 PCs juntas (sin etiqueta)">${icono('silla', 'sm')} Generar por PC</button>
      <button class="btn" id="mb-captura" title="Escribe la etiqueta de la silla o mesa de cada PC, una tras otra">${icono('teclado', 'sm')} Captura por PC</button>
      <button class="btn primario" id="mb-nuevo">${icono('mas', 'sm')} Agregar</button>` : ''}
    </div>

    <div class="mob-resumen">
      <div class="mob-dato"><b>${delLab.length}</b><span>registros</span></div>
      <div class="mob-dato"><b>${sillas.length}</b><span>sillas</span></div>
      <div class="mob-dato ${pcs && pcsConSilla < pcs ? 'aviso' : ''}" title="PCs que ya tienen una silla registrada">
        <b>${pcsConSilla}<small>/${pcs}</small></b><span>PCs con silla</span></div>
      <div class="mob-dato ${danados ? 'malo' : ''}"><b>${danados}</b><span>dañados</span></div>
      ${sinEtiqueta ? `<div class="mob-dato" title="Registros a los que aún no se les captura el número de la etiqueta"><b>${sinEtiqueta}</b><span>sin etiqueta</span></div>` : ''}
    </div>

    ${delLab.length ? `<div class="mob-filtros">
      <div class="chips" id="mb-tipos">
        <button class="chip ${!tipoFiltro ? 'on' : ''}" data-tipo="">Todos</button>
        ${tipos.map((t) => `<button class="chip ${tipoFiltro && t.toLocaleLowerCase('es') === tipoFiltro.toLocaleLowerCase('es') ? 'on' : ''}" data-tipo="${esc(t)}">${icono(iconoTipo(t), 'sm')} ${esc(t)} <small>${delLab.filter((m) => m.tipo === t).length}</small></button>`).join('')}
      </div>
      <div class="segmentado" id="mb-estado">
        ${[['', 'Cualquier estado'], ['bueno', 'Buenos'], ['regular', 'Regulares'], ['danado', 'Dañados'], ['sinpc', 'Sin PC']]
          .map(([k, t]) => `<button data-est="${k}" class="${estadoFiltro === k ? 'sel' : ''}">${t}</button>`).join('')}
      </div>
    </div>` : ''}

    ${!delLab.length ? `<div class="panel vacio-msg mob-vacio">
        ${icono('silla')}<p><b>Aún no hay mobiliario registrado${labFiltro === 'todos' ? '' : ' en este laboratorio'}.</b><br>
        ${admin ? 'Usa <b>Generar por PC</b> para registrar de una vez la silla y la mesa de cada PC (sin etiqueta; los números se capturan después con <b>Captura por PC</b>), o <b>Agregar</b> para escritorios, pizarrones, aires, etc.' : 'Cuando se registre aparecerá aquí.'}</p></div>`
      : !visibles.length ? '<div class="panel vacio-msg">Sin resultados con esos filtros.</div>'
      : grupos.map((g) => tablaGrupo(g, admin)).join('')}`;
}

function iconoTipo(t) {
  const k = t.toLocaleLowerCase('es');
  if (k === 'silla') return 'silla';
  if (k === 'mesa' || k === 'escritorio') return 'mesa';
  if (k.startsWith('cable') || k === 'extensión' || k === 'adaptador') return 'cable';
  return 'caja';
}

function tablaGrupo(g, admin) {
  const ambos = labFiltro === 'todos';
  const conPC = g.items.some((m) => m.equipos.length) || ['silla', 'mesa'].includes(g.tipo.toLocaleLowerCase('es')) || g.tipo.toLocaleLowerCase('es').startsWith('cable');
  return `<section class="panel mob-grupo">
    <div class="panel-head"><h3>${icono(iconoTipo(g.tipo), 'sm')} ${esc(g.tipo)}</h3><span class="badge">${g.items.length}</span></div>
    <div class="tabla-wrap"><table class="tabla mob-tabla">
      <thead><tr><th>No. inventario</th>${ambos ? '<th>Laboratorio</th>' : ''}${conPC ? '<th>PC</th>' : ''}<th>Estado</th><th>Descripción / ubicación</th>${admin ? '<th></th>' : ''}</tr></thead>
      <tbody>${g.items.map((m) => {
        const pcs = pcsDe(m);
        const st = ESTADOS_MOB[m.estado] || ESTADOS_MOB.bueno;
        const det = [m.descripcion, m.ubicacion].filter(Boolean).join(' · ');
        return `<tr data-id="${m.id}">
          <td class="mob-num">${m.num_inventario ? esc(m.num_inventario) : '<span class="ayuda">Sin etiqueta</span>'}${(() => { const pr = prestamoDeMob(m.id); return pr ? ` <span class="pc-prest ${vencido(pr) ? 'vencido' : ''}" title="${esc(`Prestado a ${pr.solicitante}`)}">${icono('prestamo', 'sm')}</span>` : ''; })()}</td>
          ${ambos ? `<td>${esc(labCorto(labPorId(m.laboratorio_id)))}</td>` : ''}
          ${conPC ? `<td>${pcs.length ? pcs.map((e) => `<button class="pd-pc" data-eq="${e.id}" title="Ver en el mapa (${esc(ubicacionTxt(e))})"><i class="punto st-${e.estado || 'azul'}"></i>${esc(e.numero)}</button>`).join(' ') : '<span class="ayuda">—</span>'}</td>` : ''}
          <td>${admin
            ? `<button class="mob-estado st-${st.color}" data-cambiar-estado title="Clic para cambiar"><i class="punto st-${st.color}"></i>${st.nombre}</button>`
            : `<span class="mob-estado st-${st.color}"><i class="punto st-${st.color}"></i>${st.nombre}</span>`}</td>
          <td class="mob-det">${det ? esc(det) : ''}${m.observaciones ? `<small title="${esc(m.observaciones)}">${esc(m.observaciones)}</small>` : ''}</td>
          ${admin ? `<td class="mob-acc"><button class="btn sm icon fantasma" data-editar title="Editar">${icono('editar', 'sm')}</button></td>` : ''}
        </tr>`;
      }).join('')}</tbody>
    </table></div>
  </section>`;
}

function prepararEventos() {
  cont.addEventListener('click', async (ev) => {
    const t = ev.target;
    const lab = t.closest('[data-lab]'); if (lab) { labFiltro = lab.dataset.lab === 'todos' ? 'todos' : Number(lab.dataset.lab); tipoFiltro = ''; pintar(); return; }
    const tp = t.closest('[data-tipo]'); if (tp) { tipoFiltro = tp.dataset.tipo; pintar(); return; }
    const est = t.closest('[data-est]'); if (est) { estadoFiltro = est.dataset.est; pintar(); return; }
    const pc = t.closest('.pd-pc'); if (pc) { const e = equipoPorId(Number(pc.dataset.eq)); if (e) irAEquipo(e); return; }
    if (t.closest('#mb-nuevo')) { editar(null); return; }
    if (t.closest('#mb-captura')) { capturaPorPC(); return; }
    if (t.closest('#mb-generar')) { generarPorPC(); return; }
    const fila = t.closest('tr[data-id]');
    if (!fila) return;
    const m = S.mobiliario.find((x) => x.id === Number(fila.dataset.id));
    if (!m) return;
    if (t.closest('[data-editar]')) { editar(m); return; }
    const b = t.closest('[data-cambiar-estado]');
    if (b) menuEstado(b, m, (r) => aplicarRespuesta(r));
  });
  cont.addEventListener('input', (ev) => {
    if (ev.target.id !== 'mb-q') return;
    q = ev.target.value;
    const pos = ev.target.selectionStart;
    pintar();
    const i = document.getElementById('mb-q'); i.focus(); i.setSelectionRange(pos, pos);
  });
}

/** Menú flotante Bueno / Regular / Dañado junto al botón. */
export function menuEstado(boton, m, alListo) {
  document.querySelector('.menu-estado')?.remove();
  const menu = el(`<div class="menu-estado" role="menu">
    ${Object.entries(ESTADOS_MOB).map(([k, v]) => `<button type="button" role="menuitem" data-v="${k}" class="${m.estado === k ? 'sel' : ''}"><i class="punto st-${v.color}"></i>${v.nombre}</button>`).join('')}
  </div>`);
  document.body.append(menu);
  const r = boton.getBoundingClientRect();
  menu.style.left = `${Math.min(innerWidth - menu.offsetWidth - 8, r.left)}px`;
  menu.style.top = `${r.bottom + 6}px`;
  const cerrar = () => { menu.remove(); document.removeEventListener('pointerdown', fuera, true); document.removeEventListener('keydown', esc_, true); };
  const fuera = (e) => { if (!menu.contains(e.target)) cerrar(); };
  const esc_ = (e) => { if (e.key === 'Escape') { e.stopPropagation(); cerrar(); } };
  setTimeout(() => { document.addEventListener('pointerdown', fuera, true); document.addEventListener('keydown', esc_, true); });
  menu.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-v]'); if (!b) return;
    cerrar();
    if (b.dataset.v === m.estado) return;
    try {
      const res = await api('ctrl/php/mobiliarioApi.php?accion=estado', { body: { id: m.id, estado: b.dataset.v } });
      alListo(res);
      toast(`${nombreMob(m)} → ${ESTADOS_MOB[b.dataset.v].nombre}.`);
    } catch (err) { toast(err.message, 'error'); }
  });
}

/* ------------------------------------------------------------------ */
/*  Agregar / editar                                                   */
/* ------------------------------------------------------------------ */

function comboTipo(valor, alElegir) {
  return combobox({
    placeholder: 'Silla, mesa, escritorio…', valor,
    opciones: () => S.tiposMob.map((t) => ({ valor: t, texto: t, icono: iconoTipo(t) })),
    otro: { texto: 'Otro…', placeholder: 'Ej. No-break, Regleta, Locker', alAgregar: async (t) => {
      const limpio = t.trim().replace(/\s+/g, ' ');
      const ya = S.tiposMob.find((x) => x.toLocaleLowerCase('es') === limpio.toLocaleLowerCase('es'));
      if (ya) return ya;
      const nuevo = limpio.charAt(0).toLocaleUpperCase('es') + limpio.slice(1);
      S.tiposMob = [...S.tiposMob, nuevo];
      return nuevo;
    } },
    alElegir,
  });
}

function editar(m) {
  const nuevo = !m;
  let modo = 'uno';
  const d = nuevo
    ? { laboratorio_id: labFiltro === 'todos' ? S.labId : Number(labFiltro), tipo: tipoFiltro || 'Silla', num_inventario: '', descripcion: '', estado: 'bueno', ubicacion: '', observaciones: '', equipos: [] }
    : structuredClone(m);
  const selPCs = new Set(d.equipos);

  const cuerpo = el(`<div style="display:contents">
    ${nuevo ? `<div class="segmentado mob-modo" id="mo-modo">
      <button type="button" data-m="uno" class="sel">Uno</button>
      <button type="button" data-m="varios">Varios a la vez</button>
    </div>` : ''}
    <div class="grid-2">
      <div class="campo"><span class="etiqueta">Tipo</span><div id="mo-tipo"></div></div>
      <div class="campo"><label for="mo-lab">Laboratorio</label>
        <select class="select" id="mo-lab">${S.labs.map((l) => `<option value="${l.id}" ${l.id === d.laboratorio_id ? 'selected' : ''}>${esc(labCorto(l))}</option>`).join('')}</select></div>
    </div>
    <div data-solo="uno">
      <div class="campo"><label for="mo-num">Número de inventario (etiqueta)</label>
        <input class="input mob-num-input" id="mo-num" maxlength="60" value="${esc(d.num_inventario || '')}" placeholder="Opcional si aún no lo tienes" autocomplete="off" spellcheck="false"></div>
    </div>
    <div data-solo="varios" hidden>
      <div class="campo"><label for="mo-nums">Números de etiqueta, uno por renglón</label>
        <textarea class="textarea" id="mo-nums" rows="5" placeholder="12345&#10;12346&#10;12347" spellcheck="false"></textarea>
        <span class="ayuda" id="mo-nums-ayuda">O si aún no tienes las etiquetas, deja esto vacío y escribe solo la cantidad:</span></div>
      <div class="campo" style="max-width:160px"><label for="mo-cant">Cantidad</label><input class="input" id="mo-cant" type="number" min="1" max="200" placeholder="Ej. 30"></div>
    </div>
    <div class="campo"><span class="etiqueta">Estado</span>
      <div class="segmentado" id="mo-estado">${Object.entries(ESTADOS_MOB).map(([k, v]) => `<button type="button" data-v="${k}"><i class="punto st-${v.color}"></i>${v.nombre}</button>`).join('')}</div></div>
    <div class="campo" data-solo="uno" id="mo-pcs-campo"><span class="etiqueta" id="mo-pcs-lbl">PC</span><div id="mo-pcs"></div><span class="ayuda" id="mo-pcs-ayuda"></span></div>
    <div class="grid-2">
      <div class="campo"><label for="mo-desc">Descripción <span class="ayuda" style="font-weight:500">(opcional)</span></label>
        <input class="input" id="mo-desc" maxlength="160" value="${esc(d.descripcion || '')}" placeholder="Ej. Negra de plástico, Madera"></div>
      <div class="campo"><label for="mo-ubic">Ubicación <span class="ayuda" style="font-weight:500">(opcional)</span></label>
        <input class="input" id="mo-ubic" maxlength="80" value="${esc(d.ubicacion || '')}" placeholder="Ej. Frente, Fila 2"></div>
    </div>
    <div class="campo" data-solo="uno"><label for="mo-obs">Observaciones <span class="ayuda" style="font-weight:500">(opcional)</span></label>
      <input class="input" id="mo-obs" maxlength="255" value="${esc(d.observaciones || '')}" placeholder="Ej. Le falta una rueda"></div>
    ${!nuevo && m.actualizado_en ? `<div class="meta-eq">Última actualización: ${esc(fechaCorta(m.actualizado_en))}${m.actualizado_por ? ` · ${esc(m.actualizado_por)}` : ''}</div>` : ''}
  </div>`);
  const $ = (s) => cuerpo.querySelector(s);

  const pie = el(`<div style="display:contents">
    ${nuevo ? '' : `<button class="btn fantasma peligro" type="button" data-borrar>${icono('basura', 'sm')} Eliminar</button>`}
    <span class="espacio"></span><button class="btn" data-c>Cancelar</button>
    <button class="btn primario" data-ok>${icono('check', 'sm')} ${nuevo ? 'Agregar' : 'Guardar'}</button></div>`);
  const md = abrirModal({ titulo: nuevo ? 'Agregar mobiliario' : esc(nombreMob(m)), cuerpo, pie, ancho: 560 });

  const cbTipo = comboTipo(d.tipo, (v) => { d.tipo = v; pintarPCs(); });
  $('#mo-tipo').append(cbTipo.el);

  const pintarEstado = () => $('#mo-estado').querySelectorAll('button').forEach((b) => b.classList.toggle('sel', b.dataset.v === d.estado));
  $('#mo-estado').addEventListener('click', (e) => { const b = e.target.closest('button'); if (!b) return; d.estado = b.dataset.v; pintarEstado(); });
  pintarEstado();

  // PCs ligadas: silla → una; mesa u otros → varias
  let cbPCs = null;
  function avisoPCs() {
    const ay = $('#mo-pcs-ayuda');
    const otros = [...selPCs].map((id) => {
      const ya = S.mobiliario.find((x) => x.id !== m?.id && esTipo(x, d.tipo) && x.equipos.includes(id));
      return ya ? `${equipoPorId(id)?.numero} ya tiene ${nombreMob(ya)}: se le quitará.` : '';
    }).filter(Boolean);
    ay.textContent = otros.length ? otros.join(' ') : exclusivo(d.tipo) ? 'Una silla va en una sola PC.' : 'Puede estar en varias PCs (ej. una mesa con 2 PCs).';
    ay.classList.toggle('texto-aviso', otros.length > 0);
  }
  function pintarPCs() {
    const lab = Number($('#mo-lab').value);
    [...selPCs].forEach((id) => { if (equipoPorId(id)?.laboratorio_id !== lab) selPCs.delete(id); });
    if (exclusivo(d.tipo) && selPCs.size > 1) { const [p] = selPCs; selPCs.clear(); selPCs.add(p); }
    $('#mo-pcs-lbl').textContent = exclusivo(d.tipo) ? 'PC donde está' : 'PCs donde está';
    const opciones = () => equiposOrdenados(lab).map((e) => {
      const ya = S.mobiliario.find((x) => x.id !== m?.id && esTipo(x, d.tipo) && x.equipos.includes(e.id));
      return { valor: e.id, texto: e.numero, sub: ya ? `tiene ${ya.num_inventario || 'una'}` : ubicacionTxt(e).replace('Fila ', 'F').replace(' · Lugar ', '·L') };
    });
    $('#mo-pcs').innerHTML = '';
    cbPCs = multiCombo({
      placeholder: exclusivo(d.tipo) ? 'Elige la PC (opcional)' : 'Elige las PCs (opcional)', opciones, seleccion: selPCs,
      vacioTexto: 'Sin PC',
      alCambiar: () => {
        if (exclusivo(d.tipo) && selPCs.size > 1) { const ult = [...selPCs].pop(); selPCs.clear(); selPCs.add(ult); pintarPCs(); return; }
        avisoPCs();
      },
    });
    $('#mo-pcs').append(cbPCs.el);
    avisoPCs();
  }
  $('#mo-lab').addEventListener('change', pintarPCs);
  pintarPCs();

  if (nuevo) {
    $('#mo-modo').addEventListener('click', (e) => {
      const b = e.target.closest('button'); if (!b) return;
      modo = b.dataset.m;
      $('#mo-modo').querySelectorAll('button').forEach((x) => x.classList.toggle('sel', x === b));
      cuerpo.querySelectorAll('[data-solo]').forEach((n) => { n.hidden = n.dataset.solo !== modo; });
      pie.querySelector('[data-ok]').innerHTML = `${icono('check', 'sm')} ${modo === 'varios' ? 'Agregar todos' : 'Agregar'}`;
    });
  }
  requestAnimationFrame(() => (nuevo ? cbTipo.foco() : $('#mo-num').focus()));

  pie.querySelector('[data-c]').onclick = () => md.cerrar();
  pie.querySelector('[data-borrar]')?.addEventListener('click', async () => {
    const pcs = pcsDe(m).map((e) => e.numero);
    if (!await confirmar({ titulo: 'Eliminar registro', mensaje: `¿Eliminar <b>${esc(nombreMob(m))}</b>?${pcs.length ? ` Se quitará de ${esc(pcs.join(', '))}.` : ''}`, aceptar: 'Eliminar', peligro: true })) return;
    try {
      const r = await api('ctrl/php/mobiliarioApi.php?accion=eliminar', { body: { id: m.id } });
      md.cerrar(); aplicarRespuesta(r); toast(r.mensaje);
    } catch (err) { toast(err.message, 'error'); }
  });
  const ok = pie.querySelector('[data-ok]');
  const enviar = () => conCarga(ok, async () => {
    const base = {
      laboratorio_id: Number($('#mo-lab').value), tipo: cbTipo.valor || d.tipo, estado: d.estado,
      descripcion: $('#mo-desc').value, ubicacion: $('#mo-ubic').value,
    };
    try {
      let r;
      if (modo === 'varios') {
        const numeros = $('#mo-nums').value.split(/\r?\n/).map((x) => x.trim()).filter(Boolean);
        r = await api('ctrl/php/mobiliarioApi.php?accion=agregarVarios', { body: { ...base, numeros, cantidad: Number($('#mo-cant').value) || 0 } });
      } else {
        r = await api('ctrl/php/mobiliarioApi.php?accion=guardar', { body: {
          ...base, id: m?.id, num_inventario: $('#mo-num').value, observaciones: $('#mo-obs').value, equipos: [...selPCs],
        } });
      }
      md.cerrar();
      tipoFiltro = ''; if (labFiltro !== 'todos') labFiltro = base.laboratorio_id;
      aplicarRespuesta(r);
      toast(r.mensaje);
    } catch (err) { toast(err.message, 'error'); agitar(md.modal); }
  });
  ok.onclick = enviar;
  cuerpo.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.tagName === 'INPUT' && !e.target.closest('.cbx')) { e.preventDefault(); enviar(); } });
}

/* ------------------------------------------------------------------ */
/*  Captura por PC: escribe la etiqueta de la silla (o mesa) de cada PC */
/* ------------------------------------------------------------------ */

function capturaPorPC() {
  let lab = labFiltro === 'todos' ? S.labId : Number(labFiltro);
  let tipo = tipoFiltro && !['silla', 'mesa'].includes(tipoFiltro.toLocaleLowerCase('es')) ? 'Silla' : (tipoFiltro || 'Silla');
  tipo = tipo.toLocaleLowerCase('es') === 'mesa' ? 'Mesa' : 'Silla';

  const cuerpo = el(`<div style="display:contents">
    <div class="grid-2">
      <div class="campo"><span class="etiqueta">¿Qué vas a capturar?</span>
        <div class="segmentado" id="cp-tipo"><button type="button" data-t="Silla">${icono('silla', 'sm')} Sillas</button><button type="button" data-t="Mesa">${icono('mesa', 'sm')} Mesas</button></div></div>
      <div class="campo"><label for="cp-lab">Laboratorio</label>
        <select class="select" id="cp-lab">${S.labs.map((l) => `<option value="${l.id}" ${l.id === lab ? 'selected' : ''}>${esc(labCorto(l))}</option>`).join('')}</select></div>
    </div>
    <p class="ayuda" id="cp-ayuda" style="margin:0"></p>
    <div class="cp-lista" id="cp-lista"></div>
  </div>`);
  const $ = (s) => cuerpo.querySelector(s);
  const pie = el(`<div style="display:contents"><span class="ayuda" id="cp-cuenta"></span><span class="espacio"></span><button class="btn" data-c>Cancelar</button>
    <button class="btn primario" data-ok>${icono('check', 'sm')} Guardar</button></div>`);
  const md = abrirModal({ titulo: 'Captura por PC', cuerpo, pie, ancho: 560 });

  const actualDe = (eqId) => S.mobiliario.find((m) => esTipo(m, tipo) && m.equipos.includes(eqId));
  function pintarLista() {
    $('#cp-tipo').querySelectorAll('button').forEach((b) => b.classList.toggle('sel', b.dataset.t === tipo));
    $('#cp-ayuda').innerHTML = tipo === 'Silla'
      ? 'Escribe el número de la etiqueta de la silla de cada PC y presiona <b>Enter</b> para pasar a la siguiente. Lo que dejes vacío no se cambia.'
      : 'Escribe el número de la mesa de cada PC. Si dos PCs comparten mesa, escribe <b>el mismo número</b> en las dos. Lo vacío no se cambia.';
    $('#cp-lista').innerHTML = equiposOrdenados(lab).map((e, i) => {
      const a = actualDe(e.id);
      return `<label class="cp-fila" data-eq="${e.id}">
        <span class="cp-pc"><i class="punto st-${e.estado || 'azul'}"></i>${esc(e.numero)}</span>
        <small class="cp-ubic">${esc(ubicacionTxt(e))}</small>
        <input class="input cp-num" data-i="${i}" maxlength="60" value="${esc(a?.num_inventario || '')}" data-orig="${esc(a?.num_inventario || '')}"
          placeholder="${a ? 'Sin etiqueta' : 'Etiqueta'}" autocomplete="off" spellcheck="false">
      </label>`;
    }).join('') || '<div class="vacio-msg">Este laboratorio no tiene PCs.</div>';
    contar();
  }
  const cambios = () => [...cuerpo.querySelectorAll('.cp-num')].filter((i) => i.value.trim() && i.value.trim() !== i.dataset.orig);
  function contar() {
    const n = cambios().length;
    pie.querySelector('#cp-cuenta').textContent = n ? `${n} por guardar` : '';
  }
  $('#cp-tipo').addEventListener('click', (e) => { const b = e.target.closest('button'); if (!b) return; tipo = b.dataset.t; pintarLista(); });
  $('#cp-lab').addEventListener('change', () => { lab = Number($('#cp-lab').value); pintarLista(); });
  cuerpo.addEventListener('input', (e) => { if (e.target.classList.contains('cp-num')) { e.target.closest('.cp-fila').classList.toggle('cambio', !!e.target.value.trim() && e.target.value.trim() !== e.target.dataset.orig); contar(); } });
  cuerpo.addEventListener('keydown', (e) => {
    if (!e.target.classList.contains('cp-num')) return;
    if (e.key === 'Enter' || e.key === 'ArrowDown') {
      e.preventDefault();
      const sig = cuerpo.querySelector(`.cp-num[data-i="${Number(e.target.dataset.i) + 1}"]`);
      if (sig) { sig.focus(); sig.select(); } else pie.querySelector('[data-ok]').focus();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      const ant = cuerpo.querySelector(`.cp-num[data-i="${Number(e.target.dataset.i) - 1}"]`);
      if (ant) { ant.focus(); ant.select(); }
    }
  });
  cuerpo.addEventListener('focusin', (e) => { if (e.target.classList.contains('cp-num')) e.target.select(); });
  pintarLista();
  requestAnimationFrame(() => { const i = cuerpo.querySelector('.cp-num'); i?.focus(); i?.select(); });

  pie.querySelector('[data-c]').onclick = () => md.cerrar();
  const ok = pie.querySelector('[data-ok]');
  ok.onclick = () => conCarga(ok, async () => {
    const filas = cambios().map((i) => ({ equipo_id: Number(i.closest('.cp-fila').dataset.eq), num: i.value.trim() }));
    if (!filas.length) { md.cerrar(); return; }
    try {
      const r = await api('ctrl/php/mobiliarioApi.php?accion=captura', { body: { laboratorio_id: lab, tipo, filas } });
      md.cerrar();
      labFiltro = lab; tipoFiltro = tipo;
      aplicarRespuesta(r);
      toast(r.mensaje);
    } catch (err) { toast(err.message, 'error'); agitar(md.modal); }
  });
}

/* ------------------------------------------------------------------ */
/*  Generar por PC: una silla para cada PC y una mesa por cada N juntas */
/* ------------------------------------------------------------------ */

function generarPorPC() {
  let lab = labFiltro;
  const cuerpo = el(`<div style="display:contents">
    <p style="margin:0;color:var(--texto-2)">Se registran <b>sin etiqueta</b>; después escribes los números con <b>Captura por PC</b>
      y se le ponen a esas mismas sillas y mesas. Las PCs que ya tengan silla o mesa no se tocan.</p>
    <div class="campo"><span class="etiqueta">Laboratorio</span>
      <div class="segmentado" id="gn-lab">
        <button type="button" data-lab="todos">Todos</button>
        ${S.labs.map((l) => `<button type="button" data-lab="${l.id}">${esc(labCorto(l))}</button>`).join('')}
      </div></div>
    <label class="switch"><input type="checkbox" id="gn-sillas" checked><span class="pista"></span>Una silla para cada PC</label>
    <label class="switch"><input type="checkbox" id="gn-mesas" checked><span class="pista"></span>Mesas compartidas por
      <input class="input gn-por" id="gn-por" type="number" min="1" max="10" value="2"> PCs juntas de la misma fila</label>
    <div class="gn-previa" id="gn-previa"></div>
  </div>`);
  const $ = (s) => cuerpo.querySelector(s);
  const pie = el(`<div style="display:contents"><span class="espacio"></span><button class="btn" data-c>Cancelar</button>
    <button class="btn primario" data-ok>${icono('check', 'sm')} Registrar</button></div>`);
  const md = abrirModal({ titulo: 'Generar mobiliario por PC', cuerpo, pie, ancho: 520 });

  function previa() {
    $('#gn-lab').querySelectorAll('button').forEach((b) => b.classList.toggle('sel', b.dataset.lab === String(lab)));
    const labs = lab === 'todos' ? S.labs.map((l) => l.id) : [Number(lab)];
    const por = Math.max(1, Math.min(10, Number($('#gn-por').value) || 2));
    let sillas = 0; let mesas = 0;
    labs.forEach((id) => {
      const eqs = equiposOrdenados(id);
      if ($('#gn-sillas').checked) sillas += eqs.filter((e) => !S.mobiliario.some((m) => esTipo(m, 'Silla') && m.equipos.includes(e.id))).length;
      if ($('#gn-mesas').checked) {
        const grupos = new Map();
        eqs.forEach((e) => {
          const l = e.lugar_id ? lugarPorId(e.lugar_id) : null;
          if (!l) return;
          const k = `${l.fila}-${Math.floor((l.columna - 1) / por)}`;
          if (!grupos.has(k)) grupos.set(k, []);
          grupos.get(k).push(e.id);
        });
        grupos.forEach((ids) => { if (ids.some((id) => !S.mobiliario.some((m) => esTipo(m, 'Mesa') && m.equipos.includes(id)))) mesas++; });
      }
    });
    $('#gn-previa').innerHTML = sillas + mesas
      ? `Se van a registrar <b>${sillas}</b> silla${sillas === 1 ? '' : 's'} y <b>${mesas}</b> mesa${mesas === 1 ? '' : 's'}.`
      : 'No hay nada que registrar: esas PCs ya tienen silla y mesa.';
    pie.querySelector('[data-ok]').disabled = !(sillas + mesas);
  }
  $('#gn-lab').addEventListener('click', (e) => { const b = e.target.closest('button'); if (!b) return; lab = b.dataset.lab === 'todos' ? 'todos' : Number(b.dataset.lab); previa(); });
  cuerpo.addEventListener('input', previa);
  cuerpo.addEventListener('change', previa);
  previa();

  pie.querySelector('[data-c]').onclick = () => md.cerrar();
  const ok = pie.querySelector('[data-ok]');
  ok.onclick = () => conCarga(ok, async () => {
    try {
      const r = await api('ctrl/php/mobiliarioApi.php?accion=generar', { body: {
        laboratorio_id: lab, sillas: $('#gn-sillas').checked, mesas: $('#gn-mesas').checked, por_mesa: Number($('#gn-por').value) || 2,
      } });
      md.cerrar();
      labFiltro = lab; tipoFiltro = '';
      aplicarRespuesta(r);
      toast(r.mensaje);
    } catch (err) { toast(err.message, 'error'); agitar(md.modal); }
  });
}
