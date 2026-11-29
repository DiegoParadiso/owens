import React, { useMemo, useState } from 'react';
import MainLayout from '@/Layouts/MainLayout';
import { Head, router, useForm } from '@inertiajs/react';
import Pagination from '@/Components/Pagination';

const formatDate = (date) => date ? new Date(`${date}T00:00:00`).toLocaleDateString('es-AR') : 'Sin vencimiento';
const localDateTimeNow = () => {
    const now = new Date();
    now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
    return now.toISOString().slice(0, 16);
};
const formatDateTime = (date) => date ? new Date(date.replace(' ', 'T')).toLocaleString('es-AR') : '—';

export default function Index({ products = [], productionBatches }) {
    const [plan, setPlan] = useState(null);
    const [selectedLots, setSelectedLots] = useState({});
    const [loadingPlan, setLoadingPlan] = useState(false);
    const [planError, setPlanError] = useState('');
    const [planDirty, setPlanDirty] = useState(false);
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({
        product_id: '',
        quantity: 1,
        manufactured_at: localDateTimeNow(),
        actual_quantity: 1,
        ingredient_quantities: {},
        consumed_lots: [],
    });

    const selectionIssues = useMemo(() => {
        if (!plan) return [];
        if (planDirty) return plan.requirements;
        return plan.requirements.filter((requirement) => {
            const selected = requirement.lots.reduce((sum, lot) => sum + Number(selectedLots[`${requirement.product_id}:${lot.id}`] || 0), 0);
            return requirement.shortage > 0 || selected !== requirement.required_quantity;
        });
    }, [plan, planDirty, selectedLots]);

    const calculateRequirements = async (event = null) => {
        event?.preventDefault();
        if (Object.values(data.ingredient_quantities || {}).some((quantity) => quantity === '' || !Number.isInteger(Number(quantity)))) {
            setPlanError('Completa cada cantidad de insumo con un número entero antes de recalcular.');
            return;
        }
        setPlanError('');
        setLoadingPlan(true);

        try {
            const query = new URLSearchParams({
                product_id: data.product_id,
                quantity: data.quantity,
                manufactured_at: data.manufactured_at,
            });
            Object.entries(data.ingredient_quantities || {}).forEach(([ingredientId, quantity]) => {
                if (quantity !== '') query.append(`ingredient_quantities[${ingredientId}]`, quantity);
            });
            const response = await fetch(`${route('production.requirements')}?${query}`, {
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();
            if (!response.ok) {
                const message = payload.message || Object.values(payload.errors || {}).flat().join(' ');
                throw new Error(message || 'No se pudieron calcular los insumos requeridos.');
            }

            const allocations = {};
            const lines = [];
            payload.requirements.forEach((requirement) => {
                requirement.allocations.forEach((allocation) => {
                    allocations[`${requirement.product_id}:${allocation.inventory_lot_id}`] = allocation.quantity;
                    lines.push({
                        product_id: requirement.product_id,
                        inventory_lot_id: allocation.inventory_lot_id,
                        quantity: allocation.quantity,
                    });
                });
            });
            setPlan(payload);
            setPlanDirty(false);
            setData('ingredient_quantities', Object.fromEntries(payload.requirements.map((requirement) => [requirement.product_id, requirement.required_quantity])));
            setSelectedLots(allocations);
            setData('consumed_lots', lines);
        } catch (error) {
            setPlanError(error.message);
            window.toast.warning('No se pudo calcular la producción', error.message);
        } finally {
            setLoadingPlan(false);
        }
    };

    const updateIngredientQuantity = (productId, value) => {
        setData('ingredient_quantities', {
            ...data.ingredient_quantities,
            [productId]: value === '' ? '' : Number(value),
        });
        setPlanDirty(true);
        setSelectedLots({});
        setData('consumed_lots', []);
    };

    const updateLotQuantity = (productId, lotId, value) => {
        const key = `${productId}:${lotId}`;
        const next = { ...selectedLots, [key]: Number(value) || 0 };
        setSelectedLots(next);
        setData('consumed_lots', Object.entries(next)
            .filter(([, quantity]) => quantity > 0)
            .map(([lotKey, quantity]) => {
                const [selectedProductId, inventoryLotId] = lotKey.split(':').map(Number);
                return { product_id: selectedProductId, inventory_lot_id: inventoryLotId, quantity };
            }));
    };

    const submitProduction = (event) => {
        event.preventDefault();
        post(route('production.store'), {
            preserveScroll: true,
            onSuccess: (page) => {
                const message = page.props.flash?.success || 'El lote de producción fue registrado.';
                setPlan(null);
                setPlanDirty(false);
                setSelectedLots({});
                setPlanError('');
                reset();
                window.toast.success('Producción registrada', message);
            },
            onError: (formErrors) => {
                const message = Object.values(formErrors).flat().join(' ') || 'Verifica los lotes y vuelve a calcular.';
                window.toast.error('No se registró la producción', message);
            },
        });
    };

    return (
        <MainLayout>
            <Head title="Elaboración" />
            <div className="container-fluid pt-4 px-4">
                <div className="mb-4">
                    <h4 className="mb-1 fw-bold">Elaboración</h4>
                    <p className="text-muted mb-0">Cada elaboración consume insumos por vencimiento más próximo (FEFO) y crea un lote del producto elaborado con su propia fecha de vencimiento.</p>
                </div>

                <section className="card-minimal p-4 mb-4">
                    <h5 className="fw-semibold mb-3">Registrar elaboración</h5>
                    <form onSubmit={calculateRequirements}>
                        <div className="row g-3 align-items-end">
                            <div className="col-lg-5">
                                <label htmlFor="production-product" className="form-label">Producto con receta</label>
                                <select
                                    id="production-product"
                                    className={`form-select input-clean ${errors.product_id ? 'is-invalid' : ''}`}
                                    value={data.product_id}
                                    onChange={(event) => {
                                        setData('product_id', event.target.value);
                                        setData('ingredient_quantities', {});
                                        setPlan(null);
                                        setPlanDirty(false);
                                        setSelectedLots({});
                                    }}
                                    required
                                >
                                    <option value="">Seleccionar producto</option>
                                    {products.map((product) => (
                                        <option key={product.id} value={product.id}>
                                            {product.name}{product.shelf_life_days ? ` · vida útil ${product.shelf_life_days} días` : ' · configurar vida útil'}
                                        </option>
                                    ))}
                                </select>
                                {errors.product_id && <div className="invalid-feedback">{errors.product_id}</div>}
                            </div>
                            <div className="col-sm-6 col-lg-2">
                                <label htmlFor="production-quantity" className="form-label">Cantidad a elaborar</label>
                                <input
                                    id="production-quantity"
                                    className="form-control input-clean"
                                    type="number"
                                    min="1"
                                    max="100000"
                                    step="1"
                                    value={data.quantity}
                                    onChange={(event) => {
                                        setData('quantity', event.target.value);
                                        setData('actual_quantity', event.target.value);
                                        setData('ingredient_quantities', {});
                                        setPlan(null);
                                        setPlanDirty(false);
                                        setSelectedLots({});
                                    }}
                                    required
                                />
                            </div>
                            <div className="col-sm-6 col-lg-3">
                                <label htmlFor="production-manufactured-at" className="form-label">Fecha y hora de elaboración</label>
                                <input
                                    id="production-manufactured-at"
                                    className={`form-control input-clean ${errors.manufactured_at ? 'is-invalid' : ''}`}
                                    type="datetime-local"
                                    value={data.manufactured_at}
                                    onChange={(event) => {
                                        setData('manufactured_at', event.target.value);
                                        setData('ingredient_quantities', {});
                                        clearErrors('manufactured_at');
                                        setPlan(null);
                                        setPlanDirty(false);
                                        setPlanError('');
                                        setSelectedLots({});
                                    }}
                                    required
                                />
                                {errors.manufactured_at && <div className="invalid-feedback">{errors.manufactured_at}</div>}
                            </div>
                            <div className="col-lg-2">
                                <button type="submit" className="btn btn-outline-primary" disabled={loadingPlan || !data.product_id}>
                                    {loadingPlan ? 'Calculando...' : 'Calcular insumos FEFO'}
                                </button>
                            </div>
                        </div>
                    </form>

                    {planError && <div className="alert alert-warning mt-3 mb-0">{planError}</div>}

                    {plan && (
                        <form onSubmit={submitProduction} className="mt-4">
                            <div className="alert alert-info py-2">
                                Receta versión {plan.recipe_version_id} · elaboración {formatDateTime(plan.manufactured_at)} · vencimiento del lote {formatDate(plan.expiration_date)}.
                                El máximo del BOM se propone inicialmente; puedes elegir cantidades enteras dentro de cada rango. Un mínimo de cero permite omitir ese insumo.
                            </div>

                            {planDirty && (
                                <div className="alert alert-warning py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    Cambiaste el uso de uno o más insumos. Recalcula la propuesta FEFO antes de confirmar.
                                    <button type="button" className="btn btn-sm btn-outline-primary" onClick={calculateRequirements} disabled={loadingPlan}>
                                        {loadingPlan ? 'Actualizando...' : 'Actualizar insumos y lotes FEFO'}
                                    </button>
                                </div>
                            )}

                            <div className="row g-3 mb-3">
                                <div className="col-sm-6 col-lg-4">
                                    <label htmlFor="production-actual-quantity" className="form-label">Unidades obtenidas (rendimiento real)</label>
                                    <input
                                        id="production-actual-quantity"
                                        className={`form-control input-clean ${errors.actual_quantity ? 'is-invalid' : ''}`}
                                        type="number"
                                        min="0"
                                        max={plan.quantity}
                                        step="1"
                                        value={data.actual_quantity}
                                        onChange={(event) => setData('actual_quantity', event.target.value)}
                                        required
                                    />
                                    {errors.actual_quantity && <div className="invalid-feedback">{errors.actual_quantity}</div>}
                                    <div className="form-text">
                                        Merma de proceso: {Math.max(0, Number(plan.quantity) - Number(data.actual_quantity || 0))} {plan.product?.base_unit || 'unidades'}.
                                    </div>
                                    {data.actual_quantity !== '' && Number(data.actual_quantity) === 0 && (
                                        <div className="alert alert-warning py-2 mt-2 mb-0">
                                            Se registrará la tanda con merma total. Se descontarán los insumos seleccionados, pero no se agregará stock ni se creará un lote de salida.
                                        </div>
                                    )}
                                </div>
                            </div>

                            {errors.consumed_lots && <div className="alert alert-danger py-2">{errors.consumed_lots}</div>}
                            {plan.requirements.map((requirement) => (
                                <div className="border rounded-3 p-3 mb-3" key={requirement.product_id}>
                                    <div className="d-flex flex-wrap justify-content-between gap-2 mb-2">
                                        <strong>{requirement.name}</strong>
                                        <span className="small text-muted">
                                            Requerido: {requirement.required_quantity} {requirement.unit}
                                            {requirement.required_quantity > 0 && ` · disponible FEFO: ${requirement.available_quantity} ${requirement.unit}`}
                                        </span>
                                    </div>
                                    <div className="row g-2 align-items-end mb-3">
                                        <div className="col-sm-6 col-lg-4">
                                            <label className="form-label small mb-1" htmlFor={`ingredient-quantity-${requirement.product_id}`}>
                                                Uso real por tanda ({requirement.unit})
                                            </label>
                                            <input
                                                id={`ingredient-quantity-${requirement.product_id}`}
                                                type="number"
                                                className="form-control form-control-sm input-clean"
                                                min={requirement.minimum_quantity}
                                                max={requirement.maximum_quantity}
                                                step="1"
                                                required
                                                value={data.ingredient_quantities[requirement.product_id] ?? requirement.required_quantity}
                                                onChange={(event) => updateIngredientQuantity(requirement.product_id, event.target.value)}
                                            />
                                        </div>
                                        <div className="col-sm-6 col-lg-8 small text-muted">
                                            Rango permitido: {requirement.minimum_quantity}–{requirement.maximum_quantity} {requirement.unit}
                                            {requirement.minimum_quantity === 0 && ' · Opcional: puedes usar 0'}.
                                        </div>
                                    </div>
                                    {requirement.required_quantity === 0 ? (
                                        <div className="alert alert-info py-2 mb-0">Este componente opcional se omitirá; no se descontará stock.</div>
                                    ) : (
                                        <>
                                    {requirement.expired_quantity > 0 && (
                                        <div className="alert alert-warning py-2 mb-2">
                                            Hay {requirement.expired_quantity} {requirement.unit} vencidas y excluidas de la propuesta FEFO:
                                            {' '}{requirement.expired_lots.map((lot) => `${lot.lot_code} (${formatDate(lot.expiration_date)})`).join(', ')}.
                                        </div>
                                    )}
                                    {requirement.shortage > 0 && (
                                        <div className="alert alert-danger py-2 mb-2">
                                            Faltan {requirement.shortage} {requirement.unit}; agrega stock antes de confirmar.
                                        </div>
                                    )}
                                    <div className="table-responsive">
                                        <table className="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr><th>Lote</th><th>Vencimiento</th><th>Disponible</th><th style={{ width: '150px' }}>Usar</th></tr>
                                            </thead>
                                            <tbody>
                                                {requirement.lots.map((lot) => (
                                                    <tr key={lot.id}>
                                                        <td>{lot.lot_code}</td>
                                                        <td>{formatDate(lot.expiration_date)}</td>
                                                        <td>{lot.remaining_quantity} {requirement.unit}</td>
                                                        <td>
                                                            <input
                                                                type="number"
                                                                className="form-control form-control-sm input-clean"
                                                                min="0"
                                                                max={lot.remaining_quantity}
                                                                step="1"
                                                                aria-label={`Cantidad del lote ${lot.lot_code}`}
                                                                value={selectedLots[`${requirement.product_id}:${lot.id}`] || ''}
                                                                onChange={(event) => updateLotQuantity(requirement.product_id, lot.id, event.target.value)}
                                                            />
                                                        </td>
                                                    </tr>
                                                ))}
                                                {requirement.lots.length === 0 && <tr><td colSpan="4" className="text-muted">No hay lotes vigentes disponibles.</td></tr>}
                                            </tbody>
                                        </table>
                                    </div>
                                        </>
                                    )}
                                    {!planDirty && requirement.shortage === 0 && selectionIssues.some((item) => item.product_id === requirement.product_id) && (
                                        <div className="small text-warning mt-2">La selección de lotes debe sumar exactamente {requirement.required_quantity} {requirement.unit}.</div>
                                    )}
                                </div>
                            ))}

                            <button type="submit" className="btn btn-primary" disabled={processing || selectionIssues.length > 0}>
                                {processing ? 'Registrando...' : 'Confirmar producción'}
                            </button>
                        </form>
                    )}
                </section>

                <section className="card-minimal p-4">
                    <h5 className="fw-semibold mb-3">Historial de tandas de producción</h5>
                    <div className="table-responsive">
                        <table className="table-minimal align-top">
                            <thead><tr><th>Fecha y hora</th><th>Producto / lote</th><th>Rendimiento</th><th>Vencimiento</th><th>Receta</th><th>Insumos consumidos</th><th>Responsable</th></tr></thead>
                            <tbody>
                                {productionBatches.data.map((batch) => (
                                    <tr key={batch.id}>
                                        <td>{formatDateTime(batch.manufactured_at)}</td>
                                        <td>
                                            <div className="fw-medium">{batch.product?.name}</div>
                                            <small className="text-muted">{batch.lot?.lot_code || 'Sin lote de salida'}</small>
                                        </td>
                                        <td>
                                            <div>Planificada: {batch.planned_quantity ?? batch.quantity}</div>
                                            <div>Obtenida: {batch.quantity} {batch.product?.base_unit || 'unidades'}</div>
                                            {Number(batch.planned_quantity ?? batch.quantity) > Number(batch.quantity) && (
                                                <small className="text-warning">Merma de proceso: {Number(batch.planned_quantity ?? batch.quantity) - Number(batch.quantity)}</small>
                                            )}
                                        </td>
                                        <td>{Number(batch.quantity) > 0 ? formatDate(batch.expiration_date) : 'No aplica (rendimiento cero)'}</td>
                                        <td>V{batch.recipe_version?.version_number}</td>
                                        <td>
                                            <ul className="list-unstyled small mb-0">
                                                {batch.consumptions.map((consumption) => (
                                                    <li key={consumption.id}>{consumption.lot?.product?.name}: {consumption.quantity} · {consumption.lot?.lot_code}</li>
                                                ))}
                                            </ul>
                                        </td>
                                        <td>{batch.user?.name || 'Usuario eliminado'}</td>
                                    </tr>
                                ))}
                                {productionBatches.data.length === 0 && <tr><td colSpan="7" className="text-center py-4 text-muted">Todavía no hay tandas registradas.</td></tr>}
                            </tbody>
                        </table>
                    </div>
                    <Pagination
                        links={productionBatches.links}
                        from={productionBatches.from}
                        to={productionBatches.to}
                        total={productionBatches.total}
                        perPage={productionBatches.per_page}
                        onPerPageChange={(perPage) => router.get(route('production.index'), { per_page: perPage }, {
                            preserveState: true,
                            preserveScroll: true,
                            replace: true,
                        })}
                    />
                </section>
            </div>
        </MainLayout>
    );
}