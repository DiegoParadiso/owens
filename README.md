# Sistema de Gestión - Hamburguesería "Owens"

Sistema integral de gestión de inventario, producción gastronómica y POS bajo AUP.

## Estr. del Repositorio

```text
owens-system/
├── apps/
│   └── web/                 # Aplicación principal 
├── docs/                    # Documentación y memoria técnica formal 
├── tools/                   # Scripts de mantenimiento, formateo y utilitarios
├── cypress/                 # Suites de pruebas E2E automatizadas (BDD)
├── archive/                 # Código legado archivado (core-legacy)
└── .github/workflows/       # Integración continua (GitHub Actions CI)
```

## Tecnologías Principales

- Backend: [Laravel 11](https://laravel.com) (PHP ^8.2)
- Frontend: [React 19](https://react.dev)
- Puente SPA: [Inertia.js v2](https://inertiajs.com)
- Estilos: [Tailwind CSS](https://tailwindcss.com) & [Bootstrap 5](https://getbootstrap.com)
- Persistencia: PostgreSQL 16 (Neon Serverless)
- Aseguramiento de Calidad: Cypress (BDD / E2E) & PHPUnit

## Módulos

- **Dashboard:** Métricas claves, facturación diaria y alertas.
- **Punto de Venta (POS):** Atención en mostrador, arqueo con cierre ciego y venta offline.
- **Cocina (KDS):** Pantalla interactiva en tiempo real para elaboración de comandas.
- **Recetas e Inventario:** Deducción de materias primas por receta (BOM) y registro de mermas.
- **Compras y RFQ:** Cotización automatizada y recepción de mercadería con remito digital.
- **Fidelización:** Reactivación de clientes inactivos con cupones vía mensajería.
- **Auditoría:** Bitácora inmutable de transacciones críticas del sistema.

## Instalación y Configuración Local

Ingresar a la aplicación web e instalar las dependencias si aún no están disponibles:

```bash
cd apps/web
composer install
npm install
```

Para trabajar con la aplicación local estándar, no copies ni reemplaces `.env`: la conexión puede apuntar a una base remota. Los comandos siguientes fuerzan explícitamente la base SQLite del proyecto, `database/database.sqlite`:

```bash
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan config:clear
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan migrate
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php artisan db:seed
```

`migrate` aplica las migraciones pendientes sin borrar tablas. El seeder normal valida que solo se ejecute en el entorno local/de pruebas y contra `apps/web/database/database.sqlite`; crea las cuentas originales (`admin@owens.com`, `cajero@owens.com`, `cocinero@owens.com`) y una carga inicial de ejemplo con ingredientes, recetas, proveedores, compras, vencimientos por lote, caja y ventas. Los proveedores, precios, costos, existencias y transacciones son ficticios: reemplázalos por los datos reales antes de operar comercialmente. Para cuentas nuevas la contraseña inicial es `password`; puedes definir `OWENS_INITIAL_PASSWORD` antes de sembrar. El seeder no cambia contraseñas de cuentas ya existentes y no debe usarse en producción.

Inicia Laravel en una terminal:

```bash
APP_ENV=local DB_URL= DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" APP_URL=http://127.0.0.1:8000 php artisan serve --host=127.0.0.1 --port=8000
```

En otra terminal, desde `apps/web`, inicia Vite:

```bash
npm run dev
```

Abre `http://127.0.0.1:8000/admin`. Inicia sesión con `admin@owens.com` o `cajero@owens.com` y la contraseña inicial indicada arriba. En otra terminal, ejecuta `npm run dev`. No uses `migrate:fresh`: elimina todas las tablas y su contenido de la base seleccionada. La página pública `/hacer-pedido` sigue siendo una interfaz estática y no persiste pedidos ni lee estos productos desde la base.

## Ramas

- `main`: Rama estable de entrega final y producción.
- `dev`: Rama activa de integración y desarrollo.
- `docs`: Memoria técnica y artefactos metodológicos.

## Licencia

Software propietario desarrollado para Owens Fast-Food. Todos los derechos reservados.
