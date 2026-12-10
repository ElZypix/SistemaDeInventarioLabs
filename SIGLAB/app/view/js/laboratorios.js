// view/js/laboratorios.js — Agregar, renombrar, ordenar y eliminar laboratorios (panel de Catálogos).

import { api } from './api.js';
import { icono } from './iconos.js';
import { esc, el, toast, abrirModal, confirmar, conCarga, agitar } from './ui.js';

let labs = [];
let caja = null;

/** Avisa al resto del sistema (pestañas del mapa, filtros, préstamos…) que cambiaron los laboratorios. */
const avisar = () => document.dispatchEvent(new CustomEvent('labs-cambio'));

export function panelLaboratorios() {
  return `<section class="panel ancho" id="cat-labs">
    <div class="panel-head"><h3>${icono('laboratorio')} Laboratorios <span class="badge" data-total></span></h3>
      <button class="btn sm primario" type="button" id="btn-nuevo-lab">${icono('mas', 'sm')} Nuevo laboratorio</button></div>
    <p class="ayuda lab-ayuda">El nombre y la clave corta se ven en las pestañas del mapa, en los filtros y en los reportes.
      Un laboratorio nuevo empieza vacío: en el mapa usa «Editar mapa» para agregar sus filas.</p>
    <div class="tabla-wrap" id="labs-tabla"><div class="vacio-msg">Cargando…</div></div>
  </section>`;
}

export async function montarLaboratorios(raiz) {
  caja = raiz.querySelector('#cat-labs');
  caja.querySelector('#btn-nuevo-lab').addEventListener('click', () => formLab(null));
  caja.querySelector('#labs-tabla').addEventListener('click', alClic);
  try {
    labs = (await api('ctrl/php/inventarioApi.php?accion=laboratorios')).laboratorios;
    pintar();
  } catch (err) {
    caja.querySelector('#labs-tabla').innerHTML = `<div class="vacio-msg">${esc(err.message)}</div>`;
  }
}

function usoTxt(l) {
  const p = [`${l.equipos} equipo${l.equipos === 1 ? '' : 's'}`, `${l.lugares} lugar${l.lugares === 1 ? '' : 'es'}`];
  if (l.mobiliario) p.push(`${l.mobiliario} de mobiliario`);
  return p.join(' · ');
}

function pintar() {
  const t = caja.querySelector('#labs-tabla');
  t.innerHTML = `<table class="tabla">
    <thead><tr><th style="width:74px">Orden</th><th style="width:90px">Clave</th><th>Nombre</th><th>Contenido</th><th style="width:90px"></th></tr></thead>
    <tbody>${labs.map((l, i) => {
      const ocupado = l.equipos || l.mobiliario || l.prestamos;
      const motivo = labs.length <= 1 ? 'Debe quedar al menos un laboratorio'
        : ocupado ? 'Tiene equipos, mobiliario o préstamos: muévelos o elimínalos primero' : 'Eliminar';
      return `<tr data-lab="${l.id}">
        <td><div class="lab-orden">
          <button class="btn sm icon fantasma" data-mover="-1" title="Subir" ${i === 0 ? 'disabled' : ''}>${icono('arriba', 'sm')}</button>
          <button class="btn sm icon fantasma" data-mover="1" title="Bajar" ${i === labs.length - 1 ? 'disabled' : ''}>${icono('abajo', 'sm')}</button></div></td>
        <td><span class="lab-clave">${esc(l.clave)}</span></td>
        <td><b>${esc(l.nombre)}</b></td>
        <td class="ayuda">${usoTxt(l)}</td>
        <td><div class="acciones">
          <button class="btn sm icon fantasma" data-editar-lab title="Renombrar">${icono('editar', 'sm')}</button>
          <button class="btn sm icon fantasma peligro" data-borrar-lab title="${motivo}" ${ocupado || labs.length <= 1 ? 'disabled' : ''}>${icono('basura', 'sm')}</button>
        </div></td></tr>`;
    }).join('')}</tbody></table>`;
  caja.querySelector('[data-total]').textContent = labs.length;
}

/** Sugerencia de clave mientras se escribe el nombre: "Laboratorio de Redes y Telecom" → "RT". */
function sugerirClave(nombre) {
  const limpio = nombre.trim().replace(/^laboratorio\s+(de|del)\s+/i, '');
  const palabras = limpio.split(/\s+/).filter((p) => p && !['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e'].includes(p.toLowerCase()));
  let c = palabras.map((p) => p[0]).join('').toUpperCase();
  if (c.length < 2) c = limpio.replace(/\s+/g, '').slice(0, 3).toUpperCase();
  return c.normalize('NFD').replace(/[^A-Z0-9]/g, '').slice(0, 8);
}

function formLab(l) {
  const cuerpo = el(`<form style="display:contents">
    <div class="campo"><label for="lab-n">Nombre</label>
      <input class="input" id="lab-n" maxlength="120" value="${esc(l?.nombre || '')}" placeholder="Ej. Laboratorio de Redes"></div>
    <div class="campo"><label for="lab-c">Clave corta <span style="font-weight:500;color:var(--texto-3)">(para reportes y búsquedas)</span></label>
      <input class="input" id="lab-c" maxlength="10" value="${esc(l?.clave || '')}" placeholder="Ej. RED" style="text-transform:uppercase;max-width:160px"></div>
    ${l?.equipos ? `<p class="ayuda" style="margin:0">Tiene ${l.equipos} equipo${l.equipos === 1 ? '' : 's'}; el nuevo nombre se verá en todo el sistema. No se mueve nada.</p>` : ''}
  </form>`);
  const pie = el(`<div style="display:contents"><span class="espacio"></span><button class="btn" type="button" data-c>Cancelar</button>
    <button class="btn primario" type="button" data-ok>${l ? 'Guardar' : 'Agregar laboratorio'}</button></div>`);
  const m = abrirModal({ titulo: l ? 'Renombrar laboratorio' : 'Nuevo laboratorio', cuerpo, pie, ancho: 460 });
  const nombre = cuerpo.querySelector('#lab-n');
  const clave = cuerpo.querySelector('#lab-c');
  // Mientras no la escriban a mano, la clave se sugiere sola a partir del nombre
  let claveManual = !!l;
  clave.addEventListener('input', () => { claveManual = clave.value.trim() !== ''; });
  nombre.addEventListener('input', () => { if (!claveManual) clave.value = sugerirClave(nombre.value); });
  requestAnimationFrame(() => nombre.focus());
  pie.querySelector('[data-c]').onclick = () => m.cerrar();
  const ok = pie.querySelector('[data-ok]');
  const enviar = () => conCarga(ok, async () => {
    try {
      const r = await api('ctrl/php/inventarioApi.php?accion=guardarLab', { body: { id: l?.id || 0, nombre: nombre.value, clave: clave.value } });
      labs = r.laboratorios; pintar(); m.cerrar(); toast(r.mensaje); avisar();
    } catch (err) { toast(err.message, 'error'); agitar(m.modal); }
  });
  ok.onclick = enviar;
  cuerpo.addEventListener('submit', (ev) => { ev.preventDefault(); enviar(); });
}

async function alClic(e) {
  const fila = e.target.closest('tr[data-lab]');
  if (!fila) return;
  const l = labs.find((x) => x.id === Number(fila.dataset.lab));
  const mover = e.target.closest('[data-mover]');
  if (mover && !mover.disabled) {
    try {
      labs = (await api('ctrl/php/inventarioApi.php?accion=moverLab', { body: { id: l.id, dir: Number(mover.dataset.mover) } })).laboratorios;
      pintar(); avisar();
    } catch (err) { toast(err.message, 'error'); }
    return;
  }
  if (e.target.closest('[data-editar-lab]')) { formLab(l); return; }
  const borrar = e.target.closest('[data-borrar-lab]');
  if (borrar && !borrar.disabled) {
    const ok = await confirmar({
      titulo: 'Eliminar laboratorio',
      mensaje: `¿Eliminar <b>${esc(l.nombre)}</b>?${l.lugares ? ` También se borra su mapa (${l.lugares} lugares vacíos).` : ''}`,
      aceptar: 'Eliminar', peligro: true,
    });
    if (!ok) return;
    try {
      const r = await api('ctrl/php/inventarioApi.php?accion=eliminarLab', { body: { id: l.id } });
      labs = r.laboratorios; pintar(); toast(r.mensaje); avisar();
    } catch (err) { toast(err.message, 'error'); }
  }
}
