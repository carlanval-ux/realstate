// Hoja de referencia independiente del motor financiero (bloque 1, issue #194).
//
// Recalcula los casos dorados con las fórmulas de una hoja de cálculo (PAGO, VNA,
// TIR de Excel/LibreOffice) y REDONDEAR(x; 2) en cada importe, sin usar el código
// PHP. Las cifras que imprime son las que esperan las pruebas Pest
// (CasosDoradosTest.php). Datos sintéticos: no corresponden a ningún inmueble real.
//
// Uso: node tests/Unit/Intelligence/Finance/referencia/hoja-referencia.mjs

// REDONDEAR(x; 2), mitad alejándose de cero, sin el error binario de x*100.
const r2 = (x) => {
  const s = Math.sign(x) || 1;
  return s * Number(Math.round(Number(Math.abs(x) + 'e2')) + 'e-2');
};
// PAGO(tasa; nper; va) en positivo.
const pago = (i, n, va) => (i === 0 ? va / n : (va * i) / (1 - Math.pow(1 + i, -n)));
// VNA con el flujo del año 0 incluido.
const vna = (k, flujos) => flujos.reduce((s, f, t) => s + f / Math.pow(1 + k, t), 0);
// TIR por Newton desde el 10 %, como Excel, con 1e-15 de tolerancia.
const tir = (flujos) => {
  let r = 0.1;
  for (let i = 0; i < 1000; i++) {
    const f = vna(r, flujos);
    const d = flujos.reduce((s, c, t) => s - (t * c) / Math.pow(1 + r, t + 1), 0);
    const nr = r - f / d;
    if (Math.abs(nr - r) < 1e-15) return nr;
    r = nr;
  }
  return r;
};
const euros = (x) => r2(x).toFixed(2);

function caso(c) {
  const impuestos = c.impuestos(c);
  const gastosCompra = r2(impuestos + c.notaria + c.registro + c.gestoria + c.otros);
  const inversion = r2(c.precio + gastosCompra + c.reforma);
  const prestamo = r2(c.precio * c.ltv);
  const apertura = r2(prestamo * c.comision);
  const capital = r2(inversion + apertura - prestamo);

  // Cuadro francés: cuota redondeada, intereses REDONDEAR(saldo·i; 2), última cuota ajustada.
  const i = c.tin / 12;
  const n = c.plazo * 12;
  const cuota = prestamo > 0 ? r2(pago(i, n, prestamo)) : 0;
  let saldo = prestamo;
  const meses = [];
  for (let m = 1; m <= n && saldo > 0; m++) {
    const int = r2(saldo * i);
    let amort = r2(cuota - int);
    if (m === n || amort > saldo) amort = saldo;
    saldo = r2(saldo - amort);
    meses.push({ int, amort, saldo });
  }
  const saldoTras = (m) => (m <= 0 ? prestamo : meses[Math.min(m, meses.length) - 1]?.saldo ?? 0);

  const flujos = [-capital];
  const operativos = [-capital];
  const anos = [];
  for (let t = 1; t <= c.anos; t++) {
    const fr = Math.pow(1 + c.crecRenta, t - 1);
    const fg = Math.pow(1 + c.crecGastos, t - 1);
    const bruta = r2(r2(c.renta * 12) * fr);
    const vac = r2(bruta * c.vacancia);
    const cobrada = r2(bruta - vac);
    const gestion = r2(cobrada * c.gestion);
    const gastos = r2(gestion + r2(c.ibi * fg) + r2(c.comunidad * fg) + r2(c.seguro * fg) + r2(c.mantenimiento * fg));
    const noi = r2(cobrada - gastos);
    const delAno = meses.slice(12 * (t - 1), 12 * t);
    const deuda = r2(delAno.reduce((s, x) => s + x.int + x.amort, 0));
    const cf = r2(noi - deuda);
    const venta = t === c.anos ? r2(c.reventa - r2(c.reventa * c.gastosVenta) - saldoTras(12 * c.anos)) : 0;
    flujos.push(r2(cf + venta));
    operativos.push(cf);
    anos.push({ t, bruta, vac, cobrada, gastos, noi, deuda, cf, venta });
  }

  const recuperacion = (fs) => {
    let acum = 0;
    for (let t = 0; t < fs.length; t++) {
      const antes = acum;
      acum = r2(acum + fs[t]);
      if (t === 0 && acum >= 0) return '0.00';
      if (t > 0 && acum >= 0) return (t - 1 + -antes / fs[t]).toFixed(2);
    }
    return null;
  };

  const ano1 = anos[0];
  return {
    impuestos: euros(impuestos),
    gastos_compra: euros(gastosCompra),
    inversion_total: euros(inversion),
    prestamo: euros(prestamo),
    comision_apertura: euros(apertura),
    cuota_mensual: euros(cuota),
    intereses_totales: euros(meses.reduce((s, x) => s + x.int, 0)),
    capital_aportado: euros(capital),
    anos: anos.map((a) => ({ ano: a.t, renta_bruta: euros(a.bruta), resultado_explotacion: euros(a.noi), servicio_deuda: euros(a.deuda), cash_flow: euros(a.cf), neto_venta: euros(a.venta) })),
    flujos: flujos.map(euros),
    rentabilidad_bruta: (r2(c.renta * 12) / c.precio).toFixed(8),
    rentabilidad_neta: (ano1.noi / inversion).toFixed(8),
    rentabilidad_capital_aportado: (ano1.cf / capital).toFixed(8),
    cash_flow_mensual: euros(ano1.cf / 12),
    van: euros(vna(c.descuento, flujos)),
    tir: tir(flujos).toFixed(8),
    plazo_recuperacion: recuperacion(operativos),
    plazo_recuperacion_con_venta: recuperacion(flujos),
    beneficio_neto: euros(flujos.reduce((s, f) => s + f, 0)),
  };
}

// ITP de la Comunitat Valenciana: 9 % (11 % por encima de 1.000.000 €) sobre max(precio, valor de referencia).
const itp = (c) => { const base = Math.max(c.precio, c.referencia ?? 0); return r2(base * (base > 1000000 ? 0.11 : 0.09)); };
// Obra nueva: IVA 10 % sobre el precio + AJD 1,4 % sobre max(precio, valor de referencia).
const ivaAjd = (c) => r2(c.precio * 0.10) + r2(Math.max(c.precio, c.referencia ?? 0) * 0.014);

const casos = {
  // Segunda mano con préstamo, valor de referencia por encima del precio, 10 años.
  segunda_mano_prestamo: {
    precio: 150000, referencia: 160000, impuestos: itp, notaria: 900, registro: 500, gestoria: 400, otros: 350,
    reforma: 10000, ltv: 0.70, tin: 0.03, plazo: 25, comision: 0, renta: 900, vacancia: 0.05, ibi: 350,
    comunidad: 600, seguro: 250, mantenimiento: 500, gestion: 0.04, crecRenta: 0.02, crecGastos: 0.02,
    anos: 10, reventa: 180000, gastosVenta: 0.03, descuento: 0.06,
  },
  // Obra nueva con préstamo del 80 % al 3,5 % a 30 años, comisión 0,5 %, 5 años.
  obra_nueva_prestamo: {
    precio: 200000, referencia: null, impuestos: ivaAjd, notaria: 1100, registro: 650, gestoria: 450, otros: 0,
    reforma: 0, ltv: 0.80, tin: 0.035, plazo: 30, comision: 0.005, renta: 1100, vacancia: 0.04, ibi: 420,
    comunidad: 720, seguro: 300, mantenimiento: 400, gestion: 0, crecRenta: 0.025, crecGastos: 0.02,
    anos: 5, reventa: 225000, gastosVenta: 0.035, descuento: 0.07,
  },
};

console.log(JSON.stringify(Object.fromEntries(Object.entries(casos).map(([k, c]) => [k, caso(c)])), null, 2));
