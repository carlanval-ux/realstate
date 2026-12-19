# Motor financiero de inversión (Inteligencia inmobiliaria, bloque 1)

Motor determinista en PHP puro: sin IA, sin base de datos, sin red, sin reloj ni azar. Misma entrada, mismo
resultado, en cualquier máquina. Issue #194; documento maestro `docs/clarto/inteligencia-inmobiliaria.md` §2.2.

## Qué calcula (vivienda para alquilar y vender, `residencial-1.0.0`)

| Bloque | Clase | Qué hace |
|---|---|---|
| Compra | `Tax\ComunitatValencianaTaxes`, `Tax\CustomTaxRates` | ITP o IVA + AJD; más notaría, registro, gestoría y otros gastos (importes del usuario) |
| Financiación | `Loan\FrenchLoan` | Cuadro de amortización francés mensual |
| Explotación y venta | `Residential\ResidentialMethodology` | Renta, vacancia, IBI, comunidad, seguro, mantenimiento, gestión, reventa, gastos de venta y cancelación del préstamo |
| Métricas | `ResidentialResult` | Rentabilidad bruta y neta, cash flow anual y mensual, VAN, TIR, rentabilidad sobre capital aportado, plazo de recuperación (sin la venta y con ella), beneficio neto |
| Precio máximo | `Residential\MaxPurchasePrice` | Precio más alto (en euros enteros) con el que una métrica alcanza el objetivo |
| Escenarios | `Residential\ScenarioAnalysis`, `ScenarioSet` | Pesimista, base y optimista |
| Sensibilidad | `Residential\Sensitivity` | Tablas de una y de dos variables |
| Tipologías | `InvestmentMethodology`, `MethodologyRegistry`, `AssetType` | Residencial implementada; hotelero, edificios y carteras, locales, suelo y promoción, cesiones de crédito y de remate dan `MethodologyNotAvailable` (no se les aplica el modelo de vivienda) |

Las fórmulas exactas están en el bloque de comentarios de `ResidentialMethodology`.

## Procedencia

Cada entrada es un `Traced`: valor + procedencia (`hipotesis_usuario`, `estimacion_sistema`, `dato_verificado`) +
fuente + fecha + nota. Un dato verificado sin fuente se rechaza. El resultado lleva:

* todas las entradas con su procedencia (`entradas`);
* cada métrica con la lista de entradas de las que depende y la procedencia **menos firme** de ellas: basta una
  hipótesis del usuario para que la métrica sea hipótesis; solo es «dato verificado» si todo lo que la sostiene lo es;
* los tipos de los impuestos, con su norma y la fecha en que se comprobaron.

Escenarios, sensibilidad y precio máximo cambian valores: el valor nuevo lleva la procedencia de quien lo cambia
(«estimación del sistema» en la convención estándar) y la nota guarda el original.

## Redondeo y precisión

* **Importes**: `Money`, número entero de céntimos. Sumas y restas son enteras. Nunca hay coma flotante en un importe.
* **Porcentajes y factores**: `Rate`, decimal exacto (brick/math). Un importe por un porcentaje se calcula en decimal
  exacto y se redondea **al céntimo, mitad hacia arriba** (la mitad se aleja de cero: 0,005 € → 0,01 €; −0,005 € → −0,01 €).
* **Cuándo se redondea**: cada importe intermedio en el momento en que se calcula (cuota, intereses de cada mes,
  impuestos, renta de cada año, cada gasto…), como en una hoja de cálculo con `REDONDEAR(x; 2)` en cada celda.
  El VAN se suma en decimal y se redondea una sola vez al final.
* **Potencias** (crecimiento, descuento, cuota del préstamo): por cuadrados sucesivos con 30 decimales en cada paso
  (`Decimal::power`). No dependen de la librería matemática del sistema.
* **Préstamo**: tipo mensual = TIN / 12; cuota redondeada al céntimo; la última cuota se ajusta para dejar el saldo a
  cero, como en el cuadro de un banco.
* **Ratios** (rentabilidades): 8 decimales, mitad hacia arriba. Se escriben sin ceros a la derecha («0.072»).
* **TIR**: único cálculo en coma flotante (es un ratio, no un importe). Rejilla fija de tasas de −99,99 % a 10.000 % y
  bisección hasta 1e-13; se fija a 8 decimales. Con varias raíces da «TIR múltiple» y no da cifra; sin raíz, «sin
  solución».
* **Plazo de recuperación**: interpolación lineal dentro del año, 2 decimales.
* **Precio máximo**: bisección sobre euros enteros; se devuelve el último euro que cumple el objetivo.

## Tipos fiscales cargados (Comunitat Valenciana, desde el 01/06/2026)

Comprobados el 19/12/2026 en los textos consolidados del BOE:

| Impuesto | Tipo | Norma |
|---|---|---|
| ITP, segunda mano | 9 % | Ley 13/1997 de la Generalitat, art. 13.Uno (redacción de la Ley 5/2025, art. 33). BOE-A-1998-8202 |
| ITP si el valor supera 1.000.000 € | 11 % sobre todo el valor | Ídem, art. 13.Uno, párrafo segundo |
| AJD, obra nueva | 1,4 % | Ley 13/1997, art. 14.Cuatro (redacción de la Ley 5/2025, art. 34) |
| AJD, primera copia de vivienda habitual | 0,1 % | Ley 13/1997, art. 14.Uno.a |
| IVA, vivienda | 10 % | Ley 37/1992, art. 91.Uno.1.7º. BOE-A-1992-28740 |
| IVA, VPO de régimen especial o promoción pública | 4 % | Ley 37/1992, art. 91.Dos.1.6º |

Base del ITP y del AJD: el mayor entre el precio y el valor de referencia del Catastro (art. 10 del RDL 1/1993,
redacción de la Ley 11/2021). No se aplican los tipos reducidos del ITP (art. 13.Dos a Cinco), que dependen de quién
compra: si procede, se indican con `CustomTaxRates` como hipótesis del usuario. Una escritura anterior al 01/06/2026
se rechaza con las reglas cargadas.

Notaría, registro y gestoría **no tienen valor por defecto**: los indica el usuario (o, más adelante, el sistema con
su fuente). El motor no inventa cifras.

## Fuera del alcance de la versión 1

* Impuestos sobre la renta (IRPF o Impuesto sobre Sociedades) y plusvalía municipal en la venta.
* Comisión por amortización anticipada del préstamo al vender.
* Financiación sobre el valor de tasación (se usa el precio de compra).
* La convención de escenarios (`ScenarioSet::standard()`) es una estimación del sistema, no un dato de mercado.

## Pruebas

`tests/Unit/Intelligence/Finance/`. Los casos dorados se contrastan con una hoja de referencia independiente
(`referencia/hoja-referencia.mjs`, fórmulas de hoja de cálculo) y con un caso calculado a mano.
