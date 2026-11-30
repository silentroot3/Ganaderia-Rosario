<?php
/** Estilos comunes de las hojas imprimibles para el cliente / proveedor (hoja de venta, guia, hoja de recepcion) */
function estilosDocumento() { ?>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 0; background: #eee; font-size: 12px; }
    .hoja { width: 21.6cm; max-width: 100%; min-height: 27.9cm; margin: 20px auto; background: #fff; padding: 1.4cm 1.5cm; box-shadow: 0 0 8px rgba(0,0,0,.15); }
    .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; }
    .folio { font-size: 14px; font-weight: bold; text-align: right; }
    h1 { text-align: center; font-size: 15px; margin: 18px 0 4px; }
    h2 { text-align: center; font-size: 13px; margin: 16px 0 10px; }
    .cols { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 40px; }
    .cols div { margin-bottom: 5px; }
    .sec { font-weight: bold; margin-top: 8px; border-bottom: 1px solid #111; padding-bottom: 2px; }
    .tabla-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    th { text-align: left; border-bottom: 1px solid #111; padding: 4px; font-size: 11px; }
    td { padding: 5px 4px; border-bottom: 1px solid #eee; }
    td.num, th.num { text-align: right; }
    tfoot td { font-weight: bold; border-top: 1px solid #111; border-bottom: none; }
    .arete { font-family: monospace; font-size: 13px; letter-spacing: 1px; }
    .totales { margin-left: auto; width: 280px; margin-top: 12px; }
    .totales div { display: flex; justify-content: space-between; padding: 3px 0; }
    .totales .total { font-size: 15px; font-weight: bold; border-top: 2px solid #111; padding-top: 6px; }
    .firmas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 30px; margin-top: 70px; text-align: center; }
    .firmas.dos { grid-template-columns: repeat(2, 1fr); }
    .firmas div { border-top: 1px solid #111; padding-top: 5px; }
    .acciones { text-align: center; margin: 15px; display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
    .acciones a, .acciones button { padding: 10px 22px; font-size: 14px; background: #0b4f86; color: #fff; border: none; border-radius: 6px; cursor: pointer; text-decoration: none; }
    .acciones a.sec2 { background: #6b7280; }
    .acciones .tip { align-self: center; color: #444; font-size: 13px; }
    .acciones kbd { background: #fff; border: 1px solid #999; border-radius: 4px; padding: 1px 6px; font-family: inherit; }
    @media (max-width: 700px) { .hoja { padding: 18px 14px; min-height: 0; } .cols { grid-template-columns: 1fr; } .firmas { grid-template-columns: 1fr; gap: 40px; } }
    @media print { body { background: #fff; } .hoja { margin: 0; box-shadow: none; width: auto; min-height: 0; } .acciones { display: none; } }
</style>
<?php }
