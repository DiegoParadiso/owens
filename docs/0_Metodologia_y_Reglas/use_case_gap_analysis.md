# Análisis de Brechas Funcionales (Gap Analysis) - Owens System

Para garantizar un blindaje absoluto de la arquitectura funcional del sistema, se procedió a realizar una **Matriz CRUD (Create, Read, Update, Delete)** de todas las entidades operativas reales que componen un ERP/POS gastronómico profesional. 

El objetivo es detectar cualquier entidad que quede "huérfana" (ej. que se pueda modificar pero no crear, o crear pero no eliminar).

## Matriz de Entidades vs. Casos de Uso Actuales (actualización 29/11/2026)

El estado indica lo observado en el código y las pruebas locales, no la mera existencia del caso de uso en el diseño.

Esta matriz CRUD se mantiene como análisis de brechas por entidad. Para una fila por cada UC y la relación unificada con evidencia de pruebas, consultar la [matriz única de casos de uso](../6_Prueba_y_Depuracion/6.5_matriz_unica_casos_uso.md).

| Entidad (Módulo) | Creación (C) | Lectura/Uso (R) | Actualización (U) | Borrado/Baja (D) | Estado |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Ventas** | UC-02 | POS / reportes | Precios calculados desde catálogo; vínculo obligatorio a turno abierto | UC-05 (Nota de Crédito) | PARCIAL: CP-05 verifica venta individual, stock, movimiento de efectivo y sesión; CP-30 verifica rechazo sin turno incluso con pago digital; CP-07 verifica rollback de producto individual. Anulación fiscal y reintentos AFIP siguen pendientes. |
| **Caja/Turnos** | UC-01 | UC-29 | UC-04 (Mov.) | UC-03 (Cerrar) | PARCIAL: CP-01/02 verifican los límites de apertura y persistencia; CP-03/04/10 e INT-14 verifican rechazo de egreso insuficiente sin filtrar saldo, cierre ciego con diferencia y autorización. Falta E2E Cypress, permisos/reportes completos y concurrencia real. |
| **Productos/Insumos** | UC-12 | Inventario / compras / kardex | UC-14 / unidades; ajustes, mermas y disposición de vencidos | UC-13 | PARCIAL: `inventory_lots` mantiene existencias por lote y FEFO, mientras `products.stock` conserva el agregado; `inventory_lot_movements` registra compras/reversiones, ventas/devoluciones, producción, entradas manuales, ajustes, mermas y disposición valorizada de lotes vencidos. El historial anterior no permite reconstruir saldos. |
| **Recetas** | UC-15 | POS / producción multinivel | UC-24 (nueva versión) | UC-25 (baja lógica) | PARCIAL: BOM versionado; producción acepta cantidades enteras dentro de rangos y omite componentes opcionales con mínimo cero, con máximos propuestos por defecto. El POS todavía consume máximos y no permite selección variable por línea; venta y producción conservan consumos por lote. |
| **Proveedores** | UC-18 | Compras | UC-19 | UC-20 | PARCIAL: ABM básico; RFQ y actualización de precios automatizada no demostradas. |
| **Compras/Stock** | UC-21 | Inventario / reportes / kardex | Conversión, lote y costo promedio | UC-22 | PARCIAL: recepción guarda unidad base, vencimiento opcional y referencia en el kardex; reversión bloqueada tras consumo trazable y registrada como movimiento. Faltan estados de recepción y conciliación retrospectiva anterior al kardex. |
| **Gastos Op.** | UC-28 | Reportes | (No aplica) | UC-30 | PARCIAL: rutas operativas identificadas; auditoría y anulación requieren pruebas adicionales. |
| **Cat. Gastos** | UC-33 | UC-28 | UC-34 | UC-35 | PARCIAL: CRUD encontrado; cobertura funcional pendiente. |
| **Producción Int.** | UC-16 | Stock / lotes FEFO | UC-15 | UC-23 | PARCIAL IMPLEMENTADO: ruta y pantalla protegidas, receta vigente, fecha/hora operativa configurable, asignación FEFO revisable, cantidades por insumo dentro de rangos BOM (mínimo cero para opcionales), descuento atómico y genealogía. El máximo se propone por defecto; la selección se persiste mediante los consumos por lote. Registra el rendimiento real no negativo y la merma; solo crea lote/stock de salida y distribuye costo unitario cuando la salida es positiva. Siguen pendientes concurrencia real y selección variable desde POS. |
| **Roles/Permisos** | UC-39 | Navegación por rol | UC-40 | N/A | PARCIAL: menú/recetas e inventario restringidos; autorización no es uniforme en todos los endpoints. |
| **Clientes** | UC-06 | POS | UC-07 | UC-09 | NO DEMOSTRADO: el enlace del menú llega a una pantalla genérica. |
| **Usuarios (Empleados)** | UC-37 | Configuración | UC-45 / UC-40 | UC-38 | PARCIAL: gestión de perfiles presente; suspensión y auditoría requieren verificación. |
| **Seguridad/Acceso** | UC-36 | UC-41 (Audit) | N/A | UC-03 (Logout) | PARCIAL: autenticación comprobable; pista de auditoría transversal no demostrada. |
| **Configuraciones** | UC-31 / UC-43 | Administración | UC-32 | N/A | PARCIAL: opciones actuales presentes; procesos programados no verificados. |
| **Base de Datos** | UC-42 (Backup) | Todo el Sist. | UC-44 (Sync) | N/A | PENDIENTE: backup/restore y sincronización no se validaron. |

---

## Brechas operativas pendientes

1. **Modelo físico de inventario:** los lotes existen en `inventory_lots`; el stock legado se migra sin vencimiento, y la recepción permite dejar vencimiento vacío. `inventory_lot_movements` registra aperturas, compras/reversiones, ventas/devoluciones, consumos/ingresos de producción, ajustes, mermas y disposiciones de vencimiento con saldos, costos, actor y referencia; la consulta admite filtros y paginación. La disposición retira el saldo completo solo si la fecha de vencimiento ya pasó y actualiza lote y stock agregado en una transacción. El servicio interno legado de entrada manual también registra el evento, pero no existe endpoint/pantalla para invocarlo. Los eventos previos se conservan, pero el saldo de apertura marca el inicio verificable porque el historial anterior no permite reconstruir balances.
2. **Producción por lotes:** UC-16 consume lotes FEFO, conserva versión de receta/genealogía, fecha/hora operativa configurable, cantidad planificada y salida real; calcula la merma como diferencia. La fecha/hora se almacena en `production_batches.manufactured_at`; el vencimiento sigue siendo una fecha calendario calculada desde el día seleccionado. Admite cantidades por insumo dentro del rango BOM y cero para los componentes opcionales; el máximo se propone por defecto. Admite salida cero sin crear lote/stock terminado; los consumos se conservan valorizados en el kardex, sin costo unitario de salida. Siguen pendientes pruebas de concurrencia real y la selección variable desde el POS.
3. **Integridad fiscal:** la anulación de ventas no emite Nota de Crédito; la falla de AFIP no genera estado pendiente ni reintento asíncrono.
4. **Procesos digitales:** Cocina/KDS, Clientes/CRM y persistencia de pedidos digitales no tienen vistas/rutas operativas demostradas; RFQ y fidelización programadas también siguen pendientes.
5. **Compras y auditoría:** compras crean lotes con cantidad base y vencimiento opcional; la edición/eliminación se bloquea después de consumir el lote y cada alta/reversión genera su movimiento. No hay estados de recepción ni bitácora transversal de todas las entidades; el kardex no reconstruye movimientos anteriores a su activación. La reversión de costos depende del costo promedio agregado disponible.
6. **Autorización:** existen controles por rol en inventario y recetas, pero falta revisar todos los endpoints y las rutas de gasto, compras, reportes y configuración.
7. **Verificación:** PHPUnit local pasó con 94 pruebas y 692 aserciones; `TestCase` desactiva Vite para que las pruebas HTTP no dependan del manifiesto de assets. `npm run build` terminó correctamente. Cypress se ejecutó parcialmente: pasó el spec del pedido digital público; los dos escenarios de login fallaron por `AxiosError: Network Error` en el servidor temporal. El workflow CI quedó configurado con una plantilla SQLite sin secretos y ejecución serial; sus migraciones y suite se validaron localmente, pero no se lanzó en GitHub Actions.
