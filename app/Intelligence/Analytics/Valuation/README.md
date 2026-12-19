# Valoración por comparables e indicadores de mercado (bloque 3)

Capa 2 del módulo «Inteligencia inmobiliaria» (documento maestro §2.2; encargo §3 y §5). PHP puro y determinista: no
lee la base de datos, no llama a proveedores ni a la IA. La misma entrada da la misma salida y la misma huella
(SHA-256), sea cual sea el orden de los comparables. Es una **valoración comercial**: no es un informe oficial y no
da probabilidades de venta (Fase 4).

**Muestras pensadas: de 3 a 15 comparables**, casi siempre manuales (los añade el equipo, a veces sacados de la
aplicación de Lystos o del MVI de Registradores), más el inventario propio y los datos oficiales. No hay APIs de datos
de pago (decisión del propietario, 19/12/2026).

Versiones: método `comparables-1.0.0`, ajustes `ajustes-1.0.0` (coeficientes de `InHouseEstimator` 2.0.0, que no se
toca), indicadores `mercado-1.0.0`. Cualquier cambio de regla o coeficiente sube la versión.

## Valoración (`ComparablesValuation::value()`)

Entrada: el inmueble (`Features`), los comparables (`Comparable`: oferta o cierre con prueba), la fecha de valoración,
las decisiones manuales (`ManualDecision`) y, si se tiene, el contraste oficial (por ejemplo, la cifra del estimador
de la valoración gratuita).

1. **Superficie.** Se usa la construida del inmueble; si no hay, la útil; si tampoco, la catastral (con aviso). Los
   comparables se miden con la misma; nunca se mezclan. Las tres superficies se guardan aparte con su origen.
   Discrepancia: construida y catastral difieren más del 15 %, o la útil supera a la construida.
2. **Reglas firmes** (no se pueden saltar a mano): sin precio, sin la superficie usada, otra familia (piso / casa),
   alquiler, fecha posterior a la valoración, dato estimado o proyectado (no es observación de mercado), duplicado.
3. **Duplicados** (`Market\Duplicates`): mismo grupo de deduplicación, misma referencia catastral de 20 caracteres, o
   mismo precio, superficie (±1 m²) y dormitorios a menos de 50 m. Se queda el cierre antes que la oferta y, después,
   el más reciente.
4. **Similitud** 0–100 (`Similarity`): distancia 25, superficie 20, dormitorios 10, baños 5, planta y ascensor 10,
   estado 10, antigüedad 5, extras 5 (terraza, garaje, trastero, vistas, exterior, ocupación) y fecha 10. Un dato
   que falta en cualquiera de los dos lados puntúa 0,5: ni premia ni castiga. Mínimo para entrar: 40. Sin coordenadas
   (lo normal en un comparable manual), la ubicación se puntúa por zona: mismo barrio 0,7, mismo código postal 0,6,
   mismo municipio 0,4, otra zona 0,2. Cada comparable lleva `datos`: cuántas de las 9 características se conocen en
   los dos lados.
5. **Ajustes** (`Adjustments`): cada factor se valora en cada lado con los coeficientes de la valoración gratuita
   (estado, planta y ascensor, ático, interior, terraza > 10 m², año, tamaño, garaje, trastero). El ajuste del
   comparable es «inmueble − comparable» por factor, y se suman: `€/m² ajustado = €/m² × (1 + Σ ajustes)`. Un factor
   que no se sabe en algún lado no se ajusta y queda anotado. Una oferta lleva además −10 % para pasar a precio de
   cierre (hipótesis sin calibrar). Más de ±30 % de ajustes (sin contar ese −10 %) → no es comparable.
   Orientación, vistas, eficiencia energética y ocupación no tienen coeficiente calibrado: solo cuentan en la
   similitud; si el inmueble está ocupado o alquilado, la valoración lo avisa.
6. **Decisiones manuales**: excluir siempre se aplica; incluir salta las reglas 4, 5 y 7. Siempre con motivo y usuario.
7. **Atípicos**, con 5 o más candidatos: €/m² ajustado fuera de [Q1 − 1,5·RIC, Q3 + 1,5·RIC] (Tukey; percentiles
   con interpolación lineal, como PERCENTIL.INC). Con 3 o 4, una regla estadística sería adivinar: el que se aleja más
   de un 25 % de la mediana de todos se queda dentro, pero marcado «revisar» con su motivo, para que el profesional
   lo confirme o lo excluya a mano.
8. **Mínimo 3 comparables.** Con menos: estado `datos_insuficientes`, sin cifra, con el contraste oficial si se dio.
9. **Valor**: media de los €/m² ajustados ponderada por similitud (la mitad de peso si el comparable tiene superficies
   que no cuadran) × superficie del inmueble. Se redondea a 1.000 €.
10. **Confianza**: alta con 6 o más, coeficiente de variación ≤ 10 %, similitud media ≥ 70 y al menos 6 de las 9
    características conocidas de media; media con 4 o más, ≤ 20 % y ≥ 55; si no, baja (con 3, siempre baja). Si las
    superficies del inmueble no cuadran, baja un nivel. Avisos: «muestra pequeña» con menos de 6 comparables y
    «pocos datos» si de media se conocen menos de 6 características.
11. **Intervalo**: valor ± el mayor entre el margen mínimo (alta 5 %, media 8 %, baja 12 %) y el coeficiente de
    variación, hasta 25 %; +5 puntos si las superficies del inmueble no cuadran.
12. **Escenarios**: venta rápida = límite inferior del intervalo; mercado = valor central; salida aspiracional =
    mercado ÷ 0,90 (el precio de anuncio que, con la negociación habitual, cierra en el de mercado).

`PriceSimulator::position()` sitúa un precio: €/m², percentil entre los €/m² ajustados (equivalente de cierre) y
entre los €/m² anunciados de las ofertas, diferencia con el precio de mercado y tramo del escenario.

## Indicadores (`Market\MarketIndicators::compute()`)

Entrada: muestras (`MarketSample`: ofertas y cierres del ámbito), puntos de series oficiales (`OfficialPoint`) y
fecha de cálculo. Cada indicador sale con su ficha (`IndicatorSheet`): definición, metodología, fecha, periodo de los
datos, fuentes, muestra, fiabilidad (alta ≥ 30, media ≥ 10, baja ≥ 5), tipo (observado u oficial) y notas.

- Por separado para oferta activa y para cierres: número de muestras, precio medio y mediano, €/m² construido medio y
  mediano (mínimo 5 muestras), percentiles P10–P90 y distribución en tramos (mínimo 10).
- Evolución oficial por serie: último periodo y variación interanual (o frente al periodo anterior, y lo dice).
- `requiere_fuente` mientras no haya un histórico fechado de altas, retiradas y cierres (propio o de fuentes directas):
  tiempo de comercialización, meses de inventario, diferencia oferta–cierre y ventas por nueva incorporación.
- Sin muestra suficiente: `no_calculable` con el motivo, nunca un número. Un anuncio retirado no es oferta activa ni
  venta: una compraventa necesita prueba del cierre.
