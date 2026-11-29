import React, { useState } from 'react';
import MainLayout from '@/Layouts/MainLayout';
import Drawer from '@/Components/Drawer';
import Pagination from '@/Components/Pagination';
import { Head, router, useForm } from '@inertiajs/react';

const formatDate = (date) => date ? new Date(date).toLocaleString('es-AR') : '—';
const localToday = () => {
    const today = new Date();
    return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
};
const isExpired = (lot) => Boolean(lot.expiration_date && lot.expiration_date < localToday());
const sourceLabel = (source) => ({
    opening: 'Saldo inicial',
    purchase: 'Compra',
    production: 'Producción',
    legacy_return: 'Devolución histórica',
}[source] || source);

const movementTypeLabel = (type) => ({
    opening_balance: 'Saldo de apertura',
    purchase: 'Entrada por compra',
    purchase_reversal: 'Reversión de compra',
    sale: 'Consumo por venta',
    sale_return: 'Devolución por anulación',
    production_use: 'Consumo de producción',
    production: 'Ingreso de producción',
    adjustment: 'Ajuste físico',
    waste: 'Merma',
    expired_disposal: 'Disposición por vencimiento',
    receipt: 'Entrada de inventario',
}[type] || type);

const referenceTypeLabel = (type) => ({
    sale: 'Venta',
    purchase: 'Compra',
    production_batch: 'Producción',
    kardex_opening: 'Apertura del kardex',
    legacy_history: 'Historial anterior',
}[type] || type);

const formatMoney = (value) => value === null || value === undefined
    ? '—'
    : Number(value).toLocaleString('es-AR', { style: 'currency', currency: 'ARS' });

export default function Lots({ lots, movements, products = [], filters = {}, canManageLots = true }) {
    const [selectedLot, setSelectedLot] = useState(null);
    const [movementType, setMovementType] = useState(null);
    const [filterValues, setFilterValues] = useState({ per_page: 25, ...filters });
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({
        actual_quantity: '',
        quantity: '',
        reason: '',
    });

    const openMovement = (lot, type) => {
        setSelectedLot(lot);
        setMovementType(type);
        setData({
            actual_quantity: lot.remaining_quantity,
            quantity: '',
            reason: type === 'expired_disposal' ? 'Retiro sanitario por vencimiento' : '',
        });
        clearErrors();
    };

    const closeMovement = () => {
        setSelectedLot(null);
        setMovementType(null);
        reset();
        clearErrors();
    };

    const submitMovement = (event) => {
        event.preventDefault();
        const routeName = {
            adjustment: 'inventory.lots.adjust',
            waste: 'inventory.lots.waste',
            expired_disposal: 'inventory.lots.expired-disposal',
        }[movementType];
        post(route(routeName, selectedLot.id), {
            preserveScroll: true,
            onSuccess: (page) => {
                closeMovement();
                window.toast.success('Movimiento registrado', page.props.flash?.success || 'El stock del lote fue actualizado.');
            },
            onError: (formErrors) => {
                window.toast.error('No se pudo registrar el movimiento', Object.values(formErrors).flat().join(' '));
            },
        });
    };

    const submitFilters = (event) => {
        event.preventDefault();
        router.get(route('inventory.lots.index'), filterValues, { preserveState: true, preserveScroll: true, replace: true });
    };

    const clearFilters = () => {
        const defaults = { per_page: 25 };
        setFilterValues(defaults);
        router.get(route('inventory.lots.index'), defaults, { preserveState: true, preserveScroll: true, replace: true });
    };

    return (
        <MainLayout>
            <Head title="Stock y trazabilidad" />
            <div className="container-fluid pt-4 px-4">
                <div className="mb-4">
                    <h4 className="mb-1 fw-bold">Stock y trazabilidad</h4>
                    <p className="text-muted mb-0">Los lotes muestran cuánto queda y cuándo vence; el Kardex explica cada entrada y salida. Son dos vistas del mismo inventario.</p>
                </div>

                {!canManageLots && <div className="alert alert-info">Acceso de auditoría: puedes consultar lotes y movimientos; las correcciones de stock están reservadas a Administración y Encargados.</div>}

                <section className="card-minimal p-4 mb-4">
                    <div className="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div>
                            <h5 className="fw-semibold mb-1">Existencias por lote</h5>
                            <p className="text-muted small mb-0">Saldo vigente separado por compra o elaboración. Los filtros de producto y fecha de abajo no alteran esta lista.</p>
                        </div>
                    </div>
                    <div className="table-responsive">
                        <table className="table align-middle">
                            <thead>
                                <tr>
                                    <th>Producto</th>
                                    <th>Lote</th>
                                    <th>Origen</th>
                                    <th>Vencimiento</th>
                                    <th className="text-end">Existencia</th>
                                    {canManageLots && <th className="text-end">Acciones</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {lots.data.length ? lots.data.map((lot) => (
                                    <tr key={lot.id}>
                                        <td>
                                            <div className="fw-semibold">{lot.product?.name || 'Producto eliminado'}</div>
                                            <small className="text-muted">{lot.product?.base_unit || 'unidades'}</small>
                                        </td>
                                        <td>{lot.lot_code}</td>
                                        <td>{sourceLabel(lot.source)}</td>
                                        <td>{lot.expiration_date ? new Date(`${lot.expiration_date}T00:00:00`).toLocaleDateString('es-AR') : 'Sin vencimiento'}</td>
                                        <td className="text-end fw-semibold">{lot.remaining_quantity}</td>
                                        {canManageLots && <td className="text-end text-nowrap">
                                            <button type="button" className="btn btn-sm btn-outline-primary me-1" onClick={() => openMovement(lot, 'adjustment')}>
                                                Ajustar
                                            </button>
                                            <button type="button" className="btn btn-sm btn-outline-danger" disabled={Number(lot.remaining_quantity) <= 0} onClick={() => openMovement(lot, 'waste')}>
                                                Registrar merma
                                            </button>
                                            {isExpired(lot) && Number(lot.remaining_quantity) > 0 && (
                                                <button type="button" className="btn btn-sm btn-danger ms-1" onClick={() => openMovement(lot, 'expired_disposal')}>
                                                    Disponer vencido
                                                </button>
                                            )}
                                        </td>}
                                    </tr>
                                )) : (
                                    <tr><td colSpan={canManageLots ? 6 : 5} className="text-center text-muted py-4">No hay lotes de inventario registrados.</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    <Pagination
                        links={lots.links}
                        from={lots.from}
                        to={lots.to}
                        total={lots.total}
                        perPage={lots.per_page}
                        onPerPageChange={(value) => router.get(route('inventory.lots.index'), { per_page: value }, { preserveState: true, preserveScroll: true })}
                    />
                </section>

                <section className="card-minimal p-4">
                    <div className="mb-3">
                        <h5 className="fw-semibold mb-1">Kardex · historial de movimientos</h5>
                        <p className="text-muted small mb-0">Libro cronológico de compras, ventas, producción, ajustes y mermas. Los filtros y la paginación afectan solo este historial.</p>
                    </div>
                    <form className="row g-2 align-items-end mb-3" onSubmit={submitFilters}>
                        <div className="col-12 col-md-4 col-xl-3">
                            <label htmlFor="kardex-product" className="form-label">Producto</label>
                            <select
                                id="kardex-product"
                                className="form-select input-clean"
                                value={filterValues.product_id || ''}
                                onChange={(event) => setFilterValues({ ...filterValues, product_id: event.target.value })}
                            >
                                <option value="">Todos los productos</option>
                                {products.map((product) => <option key={product.id} value={product.id}>{product.name}</option>)}
                            </select>
                        </div>
                        <div className="col-12 col-md-4 col-xl-3">
                            <label htmlFor="kardex-type" className="form-label">Tipo de movimiento</label>
                            <select
                                id="kardex-type"
                                className="form-select input-clean"
                                value={filterValues.movement_type || ''}
                                onChange={(event) => setFilterValues({ ...filterValues, movement_type: event.target.value })}
                            >
                                <option value="">Todos los tipos</option>
                                {Object.entries({
                                    opening_balance: 'Saldo de apertura',
                                    purchase: 'Entrada por compra',
                                    purchase_reversal: 'Reversión de compra',
                                    sale: 'Consumo por venta',
                                    sale_return: 'Devolución por anulación',
                                    production_use: 'Consumo de producción',
                                    production: 'Ingreso de producción',
                                    adjustment: 'Ajuste físico',
                                    waste: 'Merma',
                                    expired_disposal: 'Disposición por vencimiento',
                                    receipt: 'Entrada de inventario',
                                }).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                            </select>
                        </div>
                        <div className="col-6 col-md-2 col-xl-2">
                            <label htmlFor="kardex-from" className="form-label">Desde</label>
                            <input id="kardex-from" type="date" className="form-control input-clean" value={filterValues.from || ''} onChange={(event) => setFilterValues({ ...filterValues, from: event.target.value })} />
                        </div>
                        <div className="col-6 col-md-2 col-xl-2">
                            <label htmlFor="kardex-to" className="form-label">Hasta</label>
                            <input id="kardex-to" type="date" className="form-control input-clean" value={filterValues.to || ''} onChange={(event) => setFilterValues({ ...filterValues, to: event.target.value })} />
                        </div>
                        <div className="col-12 col-xl-2 d-flex gap-2">
                            <button type="submit" className="btn btn-primary flex-grow-1">Filtrar</button>
                            <button type="button" className="btn btn-light" onClick={clearFilters}>Limpiar</button>
                        </div>
                    </form>
                    <div className="table-responsive">
                        <table className="table align-middle" style={{ minWidth: '1250px' }}>
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Producto y lote</th>
                                    <th>Movimiento</th>
                                    <th className="text-end">Cantidad</th>
                                    <th className="text-end">Saldo producto</th>
                                    <th className="text-end">Saldo lote</th>
                                    <th className="text-end">Costo unitario</th>
                                    <th className="text-end">Valor del movimiento</th>
                                    <th>Origen / motivo</th>
                                    <th>Registrado por</th>
                                </tr>
                            </thead>
                            <tbody>
                                {movements.data.length ? movements.data.map((movement) => (
                                    <tr key={movement.id}>
                                        <td>{formatDate(movement.created_at)}</td>
                                        <td>
                                            <div>{movement.product?.name || 'Producto no disponible'}</div>
                                            <small className="text-muted">
                                                {movement.lot?.lot_code || 'Lote no asociado'} · {movement.product?.base_unit || 'unidades'}
                                            </small>
                                        </td>
                                        <td>{movementTypeLabel(movement.movement_type)}</td>
                                        <td className="text-end">{movement.quantity_delta > 0 ? '+' : ''}{movement.quantity_delta}</td>
                                        <td className="text-end">
                                            {movement.product_stock_before === null || movement.product_stock_before === undefined
                                                ? 'No reconstruible'
                                                : `${movement.product_stock_before} → ${movement.product_stock_after}`}
                                        </td>
                                        <td className="text-end">
                                            {movement.lot_quantity_before === null || movement.lot_quantity_before === undefined
                                                ? '—'
                                                : `${movement.lot_quantity_before} → ${movement.lot_quantity_after}`}
                                        </td>
                                        <td className="text-end">{formatMoney(movement.unit_cost)}</td>
                                        <td className="text-end">{formatMoney(movement.value_delta)}</td>
                                        <td>
                                            <div>{movement.reference_type ? referenceTypeLabel(movement.reference_type) : 'Sin documento'}</div>
                                            {movement.reference_id && <small className="text-muted">N.º {movement.reference_id} · </small>}
                                            <small className="text-muted">{movement.reason}</small>
                                        </td>
                                        <td>{movement.user?.name || 'Usuario eliminado'}</td>
                                    </tr>
                                )) : (
                                    <tr><td colSpan="10" className="text-center text-muted py-4">No hay movimientos para los filtros seleccionados.</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    <Pagination
                        links={movements.links}
                        from={movements.from}
                        to={movements.to}
                        total={movements.total}
                        perPage={movements.per_page}
                        onPerPageChange={(value) => router.get(route('inventory.lots.index'), { ...filterValues, per_page: value }, { preserveState: true, preserveScroll: true })}
                    />
                </section>
            </div>

            <Drawer
                isOpen={Boolean(selectedLot)}
                onClose={closeMovement}
                title={movementType === 'adjustment' ? 'Ajustar existencia del lote' : movementType === 'expired_disposal' ? 'Disponer lote vencido' : 'Registrar merma del lote'}
                width="520px"
                footer={(
                    <div className="d-flex justify-content-end gap-2">
                        <button type="button" className="btn btn-light" onClick={closeMovement} disabled={processing}>Cancelar</button>
                        <button type="submit" form="lot-movement-form" className={`btn ${movementType === 'waste' || movementType === 'expired_disposal' ? 'btn-danger' : 'btn-primary'}`} disabled={processing}>
                            {processing ? 'Guardando...' : 'Confirmar'}
                        </button>
                    </div>
                )}
            >
                {selectedLot && (
                    <form id="lot-movement-form" onSubmit={submitMovement}>
                        <div className="mb-3">
                            <div className="fw-semibold">{selectedLot.product?.name} · {selectedLot.lot_code}</div>
                            <div className="text-muted small">Saldo actual: {selectedLot.remaining_quantity} {selectedLot.product?.base_unit || 'unidades'}</div>
                        </div>
                        {movementType === 'adjustment' ? (
                            <div className="mb-3">
                                <label htmlFor="lot-actual-quantity" className="form-label">Existencia contada</label>
                                <input
                                    id="lot-actual-quantity"
                                    type="number"
                                    className={`form-control input-clean ${errors.actual_quantity ? 'is-invalid' : ''}`}
                                    min="0"
                                    max="2147483647"
                                    step="1"
                                    required
                                    value={data.actual_quantity}
                                    onChange={(event) => setData('actual_quantity', event.target.value)}
                                />
                                {errors.actual_quantity && <div className="invalid-feedback">{errors.actual_quantity}</div>}
                            </div>
                        ) : movementType === 'expired_disposal' ? (
                            <div className="alert alert-warning small">
                                Se dará de baja la existencia completa de este lote por vencimiento. El sistema lo valida nuevamente al confirmar.
                            </div>
                        ) : (
                            <div className="mb-3">
                                <label htmlFor="lot-waste-quantity" className="form-label">Cantidad de merma</label>
                                <input
                                    id="lot-waste-quantity"
                                    type="number"
                                    className={`form-control input-clean ${errors.quantity ? 'is-invalid' : ''}`}
                                    min="1"
                                    max={selectedLot.remaining_quantity}
                                    step="1"
                                    required
                                    value={data.quantity}
                                    onChange={(event) => setData('quantity', event.target.value)}
                                />
                                {errors.quantity && <div className="invalid-feedback">{errors.quantity}</div>}
                            </div>
                        )}
                        <div className="mb-3">
                            <label htmlFor="lot-movement-reason" className="form-label">Motivo</label>
                            <textarea
                                id="lot-movement-reason"
                                className={`form-control input-clean ${errors.reason ? 'is-invalid' : ''}`}
                                rows="3"
                                maxLength="255"
                                required
                                value={data.reason}
                                onChange={(event) => setData('reason', event.target.value)}
                            />
                            {errors.reason && <div className="invalid-feedback">{errors.reason}</div>}
                        </div>
                        <div className="alert alert-info small mb-0">El movimiento se guarda con usuario, fecha, saldo anterior, saldo posterior y motivo. No se puede editar ni eliminar.</div>
                    </form>
                )}
            </Drawer>
        </MainLayout>
    );
}