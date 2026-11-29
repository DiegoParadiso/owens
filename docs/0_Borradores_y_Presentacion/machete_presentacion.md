# Machete para la presentación del sistema Owens

**Corte de evidencia:** 29/11/2026  
**Uso:** apoyo rápido para presentar el estado real del sistema, mostrar una pantalla y responder preguntas sobre pruebas.

## Mensaje principal

Owens es un sistema web para gestionar una hamburguesería. El trabajo actual se concentra en ventas y caja, inventario con lotes físicos, recetas versionadas y producción; varias integraciones y automatizaciones siguen en construcción. El modelo de datos ya tiene una implementación conectada a pantallas y rutas, pero el alcance funcional y la evidencia de pruebas deben explicarse sin confundir diseño con operación completa.

**Frase breve para abrir:** “Además del modelo de datos, voy a mostrar un recorrido visible del sistema y explicar qué está respaldado por pruebas automatizadas y qué sigue como trabajo pendiente”.

## Importante: estado de los tres procesos inteligentes

Los tres procesos aparecen definidos en la arquitectura y en la documentación de presentación, pero **la evidencia actual no permite decir que los tres estén operativos**. Para su estado funcional, tomar como referencia la [matriz 6.5](../6_Prueba_y_Depuracion/6.5_matriz_unica_casos_uso.md), no los borradores que los describen como terminados.

| Proceso definido | Caso de uso | Estado que puedo defender hoy | Qué decir en la presentación |
| :--- | :---: | :--- | :--- |
| Solicitud de cotización / reabastecimiento | UC-46 | Pendiente. La matriz no registra ruta, proceso ni prueba ejecutada que demuestre la automatización. | “Está definido como objetivo; todavía no está demostrado como proceso automático operativo”. |
| Validación fiscal electrónica AFIP | UC-47 | Parcial. Existe `AfipService` y el flujo de venta invoca la solicitud de CAE, pero CP-08/INT-04 y los escenarios de éxito, indisponibilidad y reintento siguen pendientes. | “Hay integración iniciada; no afirmo autorización fiscal confiable de punta a punta ni reintentos”. No hacer llamadas a AFIP real durante la demo. |
| Fidelización por inactividad | UC-48 | Pendiente. No hay proceso programado, envío ni prueba ejecutada demostrados en la matriz. | “Está diseñado como proceso futuro; no lo presento como una automatización disponible”. |

Si preguntan por qué el documento de arquitectura los enumera, responder: **una definición de diseño explica el comportamiento esperado; no prueba que ese comportamiento esté implementado y validado**.

## Qué mostrar

### Recorrido principal recomendado: pedido digital público

Es el recorrido de interfaz con evidencia E2E aprobada registrada. Abrir `/hacer-pedido` y seguir el escenario `pedido_digital.cy.js`:

1. Elegir tamaño **Doble**.
2. Agregar **Extra Bacon**.
3. Elegir **Envío a Domicilio** e ingresar una dirección ficticia.
4. Agregar el producto al carrito y revisar el resumen.
5. Confirmar la generación del enlace de WhatsApp; detenerse antes de enviar el mensaje.

**Qué está probado:** Cypress verificó que el enlace se construye con el producto y los datos ingresados.  
**Límite importante:** no demuestra que el pedido se guarde en Owens, se envíe realmente ni aparezca en una pantalla de cocina/KDS. Usar datos ficticios y no completar un envío real.

### Recorridos alternativos, solo después de una comprobación manual

Las pruebas PHPUnit dan evidencia de backend e integración, no certifican que cada pantalla esté lista para una demo en vivo. Si queda tiempo, probar primero inicio de sesión y datos en la base aislada; mostrar solo lo que se haya recorrido exitosamente:

- **Venta en efectivo y caja:** una venta de prueba de `$120` queda asociada al turno, descuenta una unidad de stock y registra el movimiento de efectivo (CP-05). La apertura en cero y el rechazo de un monto negativo están probados (CP-01/02); el cierre ciego y su diferencia también tienen pruebas locales (CP-03/04/10). El recorrido visual completo no tiene Cypress aprobado.
- **Lotes / inventario / producción:** el sistema tiene pantallas y rutas de inventario por lotes y producción. Hay cobertura PHPUnit de ajustes, mermas, FEFO, producción y kardex; no hay una corrida E2E aprobada que certifique el recorrido visual completo. No prometer que las vistas se verificaron de extremo a extremo.

**Orden sugerido para una exposición corta:** explicar en una frase el objetivo del sistema; mostrar el pedido digital público; cerrar con el estado de inventario y los tres procesos inteligentes, separando lo implementado de lo pendiente. Si el login o cualquier pantalla protegida falla en el ensayo, no improvisar una demo con datos reales: usar la evidencia documentada de PHPUnit.

## Qué significan inventario, lotes y preparaciones

- **Lote:** una partida concreta recibida en una compra o creada por elaboración; conserva cantidad, costo y vencimiento. Dos recepciones del mismo ingrediente son lotes distintos porque pueden tener fechas de vencimiento diferentes.
- **Kardex:** el historial cronológico de entradas, ventas, producción, ajustes y mermas. No es otra existencia: explica cómo llegó el saldo actual.
- **Elaboración:** transforma insumos mediante una receta, descuenta los lotes que vencen primero (FEFO) y crea un nuevo lote con su vencimiento.
- **Preparación interna:** un componente elaborado que se usa en otra receta, como una salsa propia o cebolla caramelizada; no necesita venderse por separado. Sus insumos y su lote elaborado quedan trazados.
- **Auditor:** puede consultar lotes y Kardex, pero no corregir ni descontar stock.

## Cómo iniciar el sistema local original

La aplicación puede tener `.env` apuntando a PostgreSQL remoto; estos comandos fijan SQLite local por ejecución sin editar `.env`. Desde `apps/web`, migrar y cargar datos solo la primera vez:

```bash
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan config:clear
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan migrate
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan db:seed
```

`migrate` aplica cambios sin borrar tablas. El seed normal comprueba entorno, driver y ruta; carga las cuentas originales, recetas, componentes, proveedores, compras con vencimientos y ejemplos enlazados de caja/ventas. Se ejecuta una sola vez; repetirlo no duplica la carga. Los precios, costos, proveedores, existencias y ventas de inicio son ficticios: reemplázalos antes de registrar operaciones comerciales reales. No ejecutes `migrate:fresh`, que elimina todas las tablas de la base seleccionada, y no cambies `.env` para esta prueba local.

Inicia Laravel en una terminal:

```bash
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" APP_URL=http://127.0.0.1:8000 php artisan serve --host=127.0.0.1 --port=8000
```

En otra terminal, desde `apps/web`, inicia Vite con `npm run dev`. Abre `http://127.0.0.1:8000/admin` e inicia sesión con `admin@owens.com` o `cajero@owens.com`; para cuentas recién creadas, la contraseña inicial es `password`. El seeder no cambia contraseñas de cuentas existentes. La base local utilizada es `database/database.sqlite`.

La vista `/hacer-pedido` aún tiene menú estático en `BurgerSelector.jsx`: no lee estos productos ni persiste pedidos. Las pantallas administrativas muestran las recetas, compras, existencias, Kardex, proveedores, ventas y caja de la base SQLite local.

## Pruebas y cifras que puedo citar

| Herramienta | Para qué sirve en Owens | Resultado registrado |
| :--- | :--- | :--- |
| PHPUnit 11 | Pruebas unitarias, funcionales y de integración Laravel sobre backend y base aislada. | Suite local aprobada: **94 pruebas, 692 aserciones**; 2 deprecaciones. No se midió porcentaje de cobertura global. |
| Cypress 16.1.1 | Pruebas E2E en navegador, desde la interfaz hacia el sistema. | Corrida parcial de 8 specs: 1 escenario de pedido digital aprobado; 2 escenarios de login fallaron con `AxiosError: Network Error`; los otros 6 specs no se ejecutaron. |
| Vite | Compilación de los recursos de la interfaz. | `npm run build` terminó correctamente; reportó avisos de Browserslist, recursos diferidos a runtime y uso de `eval` en Lottie. |
| GitHub Actions | Integración continua del repositorio. | El workflow no se ejecutó en GitHub Actions en esta verificación; no decir que CI está aprobado. |

**Versiones locales observadas:** PHP 8.5.1, Laravel Framework 11.48.0, Cypress 16.1.1 y Node 24.15.0.

Comando para repetir PHPUnit desde `apps/web`:

```bash
DB_CONNECTION=sqlite DB_DATABASE=:memory: ./vendor/bin/phpunit
```

Prueba focalizada de la carga inicial local:

```bash
./vendor/bin/phpunit tests/Feature/LocalOperationsSeederTest.php
```

Comando para repetir únicamente el E2E aprobado, con el servidor local levantado:

```bash
../../node_modules/.bin/cypress run --spec cypress/e2e/pedido_digital.cy.js
```

La corrida Cypress registrada fue parcial y no valida login, caja, POS, reportes, persistencia de pedidos ni KDS. Un archivo de prueba que existe no equivale a una prueba ejecutada y aprobada.

## Respuestas rápidas

- **¿Qué está probado?** “La suite local de PHPUnit tiene 94 pruebas y 692 aserciones; el único escenario E2E aprobado registrado es la generación del enlace del pedido digital”.
- **¿Cuál es la cobertura?** “No tengo un porcentaje global medido; informo pruebas y aserciones ejecutadas, no un porcentaje supuesto”.
- **¿Los tres procesos inteligentes están funcionando?** “Están definidos en el diseño. Reabastecimiento y fidelización figuran pendientes; AFIP está parcial y su resultado ante fallos no está validado”.
- **¿El pedido digital queda guardado?** “El escenario probado verifica el armado del pedido y el enlace de WhatsApp; no la persistencia ni el envío a cocina”.
- **¿Se ejecutó CI?** “No en esta verificación; las cifras corresponden a ejecuciones locales”.
- **¿La aplicación usa una base local?** “La configuración existente puede apuntar a Neon; los comandos locales fijan `database/database.sqlite` y el seeder normal rechaza PostgreSQL o cualquier otra ruta”.

## Fuentes de evidencia

- [Matriz única de casos de uso 6.5](../6_Prueba_y_Depuracion/6.5_matriz_unica_casos_uso.md)
- [Plan de pruebas 6.1](../6_Prueba_y_Depuracion/6.1_plan_de_pruebas.md)
- [Casos de prueba 6.2](../6_Prueba_y_Depuracion/6.2_casos_de_prueba.md)
- [Definición de procesos inteligentes](../2_Requisitos_y_Arquitectura/2.6_procesos_inteligentes.md)
- [Prueba E2E del pedido digital](../../apps/web/cypress/e2e/pedido_digital.cy.js)