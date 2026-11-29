import React, { useState } from 'react';
import MainLayout from '@/Layouts/MainLayout';
import Drawer from '@/Components/Drawer';
import { Head, router, useForm } from '@inertiajs/react';
import { confirmAction } from '@/Utils/Alerts';
import { formatCurrency } from '@/Utils/Formatters';
import Pagination from '@/Components/Pagination';

const categories = [
    { value: 'burger', label: 'Hamburguesas', singular: 'Hamburguesa' },
    { value: 'extra', label: 'Extras', singular: 'Extra' },
    { value: 'production_formula', label: 'Preparaciones internas', singular: 'Preparación interna' },
    { value: 'combo', label: 'Combos', singular: 'Combo' },
];

const today = () => new Date().toISOString().slice(0, 10);

const emptyRow = () => ({
    id: `${Date.now()}-${Math.random()}`,
    child_product_id: '',
    minimum_quantity: '0',
    maximum_quantity: '1',
});

const toRecipeItems = (rows) => rows.map(({ id, ...item }) => item);

export default function RecipeCatalog({ products, supplies = [], category = 'burger', search = '' }) {
    const [showDrawer, setShowDrawer] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [rows, setRows] = useState([]);
    const [searchQuery, setSearchQuery] = useState(search);
    const { data, setData, post, put, delete: destroy, processing, errors, reset, clearErrors } = useForm({
        name: '',
        price: '',
        category,
        valid_from: today(),
        shelf_life_days: '',
        items: [],
    });

    const currentCategory = categories.find((item) => item.value === category) || categories[0];
    const ingredientById = new Map(supplies.map((supply) => [String(supply.id), supply]));
    const theoreticalCost = rows.reduce((total, row) => {
        const ingredient = ingredientById.get(String(row.child_product_id));
        return total + (ingredient ? Number(ingredient.cost || 0) * Number(row.maximum_quantity || 0) : 0);
    }, 0);

    const updateRows = (nextRows) => {
        setRows(nextRows);
        setData('items', toRecipeItems(nextRows));
    };

    const openCreateDrawer = () => {
        const newRows = [emptyRow()];
        setEditingItem(null);
        setRows(newRows);
        clearErrors();
        setData({
            name: '',
            price: '',
            category,
            valid_from: today(),
            shelf_life_days: '',
            items: toRecipeItems(newRows),
        });
        setShowDrawer(true);
    };

    const openEditDrawer = (item) => {
        const editRows = item.components.length
            ? item.components.map((component) => ({
                id: `${Date.now()}-${component.child_product_id}`,
                child_product_id: String(component.child_product_id),
                minimum_quantity: String(component.minimum_quantity),
                maximum_quantity: String(component.maximum_quantity),
            }))
            : [emptyRow()];

        setEditingItem(item);
        setRows(editRows);
        clearErrors();
        setData({
            name: item.name,
            price: String(item.price ?? ''),
            category: item.category,
            valid_from: item.valid_from && item.valid_from > today() ? item.valid_from : today(),
            shelf_life_days: item.shelf_life_days ? String(item.shelf_life_days) : '',
            items: toRecipeItems(editRows),
        });
        setShowDrawer(true);
    };

    const updateRow = (id, field, value) => {
        if (field === 'child_product_id' && value !== '' && rows.some((row) => row.id !== id && row.child_product_id === value)) {
            window.toast.error('Ingrediente duplicado', 'Cada insumo puede agregarse una sola vez a la receta.');
            return;
        }

        updateRows(rows.map((row) => row.id === id ? { ...row, [field]: value } : row));
    };

    const addRow = () => updateRows([...rows, emptyRow()]);

    const removeRow = (id) => updateRows(rows.filter((row) => row.id !== id));

    const closeDrawer = () => {
        setShowDrawer(false);
        setEditingItem(null);
        setRows([]);
        clearErrors();
        reset();
    };

    const handleSubmit = async (event) => {
        event?.preventDefault();
        const updating = Boolean(editingItem);
        const accepted = await confirmAction({
            title: updating ? 'Publicar nueva versión' : 'Publicar receta',
            category: 'Catálogo de Recetas BOM',
            message: updating
                ? `¿Confirma la nueva versión de ${data.name}? La fórmula anterior se conserva en el historial.`
                : `¿Confirma la publicación de la receta ${data.name} en el menú activo?`,
            variant: 'info',
            confirmText: updating ? 'PUBLICAR NUEVA VERSIÓN' : 'PUBLICAR RECETA',
            cancelText: 'CANCELAR',
        });

        if (!accepted) return;

        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setShowDrawer(false);
                setEditingItem(null);
                setRows([]);
                reset();
                window.toast.success(
                    updating ? 'Receta actualizada' : 'Receta publicada',
                    updating ? 'La nueva versión quedó vigente.' : 'La receta y sus ingredientes fueron guardados.'
                );
            },
            onError: () => {
                window.toast.error('Revisá la receta', 'No se pudo guardar hasta corregir los campos indicados.');
            },
        };

        if (updating) {
            put(route('product.updateMenu', editingItem.id), options);
        } else {
            post(route('product.storeMenu'), options);
        }
    };

    const handleDeactivate = async (item) => {
        const accepted = await confirmAction({
            title: 'Inactivar producto del menú',
            category: 'Inactivación',
            message: `¿Confirma que desea inactivar ${item.name}? Se conservarán su receta y las ventas históricas.`,
            variant: 'danger',
            confirmText: 'INACTIVAR',
            cancelText: 'CANCELAR',
        });

        if (!accepted) return;

        destroy(route('product.destroyMenu', item.id), {
            preserveScroll: true,
            onSuccess: () => window.toast.success('Producto inactivado', 'Se conservó el historial de la receta.'),
            onError: () => window.toast.error('No se pudo inactivar', 'El producto puede ser requerido por una receta o combo activo.'),
        });
    };

    const handleSearch = (event) => {
        event.preventDefault();
        router.get(route('product.indexMenu'), {
            category,
            search: searchQuery.trim() || undefined,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };

    const handleCategoryChange = (nextCategory) => {
        router.get(route('product.indexMenu'), {
            category: nextCategory,
            search: searchQuery.trim() || undefined,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };

    const clearFilters = () => {
        setSearchQuery('');
        router.get(route('product.indexMenu'), { category: 'burger' }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <MainLayout>
            <Head title="Menú y Recetas" />
            <div className="container-fluid pt-4 px-4">
                <div className="d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <h4 className="mb-1 fw-bold">Menú y Recetas</h4>
                        <p className="text-muted mb-0">Catálogo comercial y fichas técnicas versionadas</p>
                    </div>
                    <button type="button" className="btn btn-primary rounded-pill px-3" onClick={openCreateDrawer}>
                        <i className="bi bi-plus-lg me-2"></i>Alta de Producto / Receta
                    </button>
                </div>

                <form className="card-minimal p-3 mb-3" onSubmit={handleSearch}>
                    <div className="d-flex gap-2">
                        <input
                            type="search"
                            className="form-control input-clean"
                            aria-label="Buscar productos del menú"
                            placeholder="Buscar por nombre..."
                            value={searchQuery}
                            onChange={(event) => setSearchQuery(event.target.value)}
                        />
                        <button type="submit" className="btn btn-outline-primary">Buscar</button>
                        <button type="button" className="btn btn-light" onClick={clearFilters}>Limpiar filtros</button>
                    </div>
                </form>

                <div className="nav nav-tabs mb-3 border-bottom-0 gap-3" role="tablist" aria-label="Categorías del menú">
                    {categories.map((item) => (
                        <button
                            key={item.value}
                            type="button"
                            role="tab"
                            aria-selected={category === item.value}
                            className={`nav-link border-0 bg-transparent px-0 ${category === item.value ? 'text-primary fw-bold' : 'text-muted'}`}
                            onClick={() => handleCategoryChange(item.value)}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>

                <div className="card-minimal">
                    <div className="table-responsive">
                        <table className="table-minimal align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Nombre</th>
                                    <th scope="col">Categoría</th>
                                    <th scope="col" className="text-end">Precio</th>
                                    <th scope="col" className="text-end">Costo teórico</th>
                                    <th scope="col" className="text-center">Versión</th>
                                    <th scope="col">Estado</th>
                                    <th scope="col" className="text-center">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                {products.data.map((item) => (
                                    <tr key={item.id}>
                                        <td className="fw-medium">{item.name}</td>
                                        <td>{categories.find((entry) => entry.value === item.category)?.label}</td>
                                        <td className="text-end">{formatCurrency(item.price)}</td>
                                        <td className="text-end">{formatCurrency(item.cost)}</td>
                                        <td className="text-center">{item.active_version_number ? `v${item.active_version_number}` : 'Sin receta'}</td>
                                        <td>
                                            <span className={`badge ${item.is_active ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary'}`}>
                                                {item.is_active ? 'Activo' : 'Inactivo'}
                                            </span>
                                        </td>
                                        <td className="text-center">
                                            <div className="d-flex justify-content-center gap-1">
                                                <button
                                                    type="button"
                                                    className="btn btn-sm text-muted"
                                                    title="Editar receta"
                                                    aria-label={`Editar receta ${item.name}`}
                                                    disabled={!item.is_active}
                                                    onClick={() => openEditDrawer(item)}
                                                >
                                                    <i className="bi bi-pencil-square"></i>
                                                </button>
                                                <button
                                                    type="button"
                                                    className="btn btn-sm text-danger"
                                                    title="Inactivar producto"
                                                    aria-label={`Inactivar ${item.name}`}
                                                    disabled={!item.is_active}
                                                    onClick={() => handleDeactivate(item)}
                                                >
                                                    <i className="bi bi-trash-fill"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {products.data.length === 0 && (
                                    <tr>
                                        <td colSpan="7" className="text-center py-4 text-muted">
                                            No hay {currentCategory.label.toLowerCase()} que coincidan con los filtros.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    <Pagination
                        links={products.links}
                        from={products.from}
                        to={products.to}
                        total={products.total}
                        perPage={products.per_page}
                        onPerPageChange={(perPage) => router.get(route('product.indexMenu'), {
                            category,
                            search: searchQuery.trim() || undefined,
                            per_page: perPage,
                        }, { preserveState: true, preserveScroll: true, replace: true })}
                    />
                </div>
            </div>

            <Drawer
                isOpen={showDrawer}
                onClose={closeDrawer}
                title={editingItem ? 'Editar receta' : `Alta de ${currentCategory.singular}`}
                footer={(
                    <>
                        <button type="button" className="btn btn-light" onClick={closeDrawer} disabled={processing}>Cancelar</button>
                        <button type="button" className="btn btn-primary" onClick={handleSubmit} disabled={processing}>
                            {processing ? 'Guardando...' : editingItem ? 'Guardar Nueva Versión' : 'Publicar Receta'}
                        </button>
                    </>
                )}
            >
                <form id="menuRecipeForm" onSubmit={handleSubmit}>
                    <div className="mb-3">
                        <label htmlFor="menu-item-name" className="form-label">Nombre del ítem</label>
                        <input
                            id="menu-item-name"
                            type="text"
                            className={`form-control input-clean ${errors.name ? 'is-invalid' : ''}`}
                            maxLength="255"
                            required
                            value={data.name}
                            onChange={(event) => setData('name', event.target.value)}
                        />
                        {errors.name && <div className="invalid-feedback">{errors.name}</div>}
                    </div>

                    <div className="row g-3 mb-3">
                        <div className="col-md-6">
                            <label htmlFor="menu-item-category" className="form-label">Categoría</label>
                            <select
                                id="menu-item-category"
                                className={`form-select ${errors.category ? 'is-invalid' : ''}`}
                                value={data.category}
                                onChange={(event) => setData('category', event.target.value)}
                            >
                                {categories.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
                            </select>
                            {errors.category && <div className="invalid-feedback">{errors.category}</div>}
                        </div>
                        <div className="col-md-6">
                            <label htmlFor="menu-item-price" className="form-label">
                                {data.category === 'production_formula' ? 'Precio de venta (opcional)' : 'Precio de venta'}
                            </label>
                            <input
                                id="menu-item-price"
                                type="number"
                                className={`form-control input-clean ${errors.price ? 'is-invalid' : ''}`}
                                min={data.category === 'production_formula' ? '0' : '0.01'}
                                step="0.01"
                                required={data.category !== 'production_formula'}
                                value={data.price}
                                onChange={(event) => setData('price', event.target.value)}
                            />
                            {errors.price && <div className="invalid-feedback">{errors.price}</div>}
                        </div>
                        <div className="col-12">
                            <label htmlFor="recipe-valid-from" className="form-label">Fecha desde</label>
                            <input
                                id="recipe-valid-from"
                                type="date"
                                className={`form-control input-clean ${errors.valid_from ? 'is-invalid' : ''}`}
                                required
                                value={data.valid_from}
                                onChange={(event) => setData('valid_from', event.target.value)}
                            />
                            {errors.valid_from && <div className="invalid-feedback">{errors.valid_from}</div>}
                        </div>
                        <div className="col-12">
                            <label htmlFor="menu-item-shelf-life" className="form-label">Vida útil para producción (días)</label>
                            <input
                                id="menu-item-shelf-life"
                                type="number"
                                className={`form-control input-clean ${errors.shelf_life_days ? 'is-invalid' : ''}`}
                                min="1"
                                max="3650"
                                step="1"
                                value={data.shelf_life_days}
                                onChange={(event) => setData('shelf_life_days', event.target.value)}
                            />
                            <div className="form-text">Obligatoria para registrar producción; el vencimiento se calcula desde la fecha de elaboración.</div>
                            {errors.shelf_life_days && <div className="invalid-feedback">{errors.shelf_life_days}</div>}
                        </div>
                    </div>

                    {data.category === 'production_formula' && (
                        <div className="alert alert-info py-2">
                            Es una preparación que se elabora para usar como componente de otra receta (por ejemplo, cebolla caramelizada o una salsa propia). Consume insumos comprados y genera un lote con su vencimiento; no es necesario venderla por separado.
                        </div>
                    )}

                    <div className="d-flex justify-content-between align-items-center mb-2">
                        <h6 className="fw-semibold mb-0">Ingredientes y tolerancias</h6>
                        <button type="button" className="btn btn-sm btn-outline-primary" onClick={addRow}>
                            <i className="bi bi-plus-lg me-1"></i>Agregar insumo a receta
                        </button>
                    </div>

                    {errors.items && <div className="alert alert-danger py-2">{errors.items}</div>}
                    <div className="table-responsive">
                        <table className="table table-sm align-middle">
                            <thead>
                                <tr>
                                    <th>Insumo componente</th>
                                    <th style={{ width: '125px' }}>Mínimo</th>
                                    <th style={{ width: '125px' }}>Máximo</th>
                                    <th style={{ width: '54px' }}></th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row, index) => {
                                    const availableSupplies = supplies.filter((supply) => !editingItem || supply.id !== editingItem.id);
                                    return (
                                        <tr key={row.id}>
                                            <td>
                                                <select
                                                    className={`form-select form-select-sm ${errors[`items.${index}.child_product_id`] ? 'is-invalid' : ''}`}
                                                    aria-label={`Insumo componente ${index + 1}`}
                                                    value={row.child_product_id}
                                                    onChange={(event) => updateRow(row.id, 'child_product_id', event.target.value)}
                                                >
                                                    <option value="">Seleccionar insumo</option>
                                                    {availableSupplies.map((supply) => (
                                                        <option key={supply.id} value={supply.id}>
                                                            {supply.name}{supply.base_unit ? ` (${supply.base_unit})` : ''}
                                                        </option>
                                                    ))}
                                                </select>
                                                {errors[`items.${index}.child_product_id`] && <div className="invalid-feedback">{errors[`items.${index}.child_product_id`]}</div>}
                                            </td>
                                            <td>
                                                <input
                                                    type="number"
                                                    className={`form-control form-control-sm ${errors[`items.${index}.minimum_quantity`] ? 'is-invalid' : ''}`}
                                                    min="0"
                                                    step="1"
                                                    aria-label={`Cantidad mínima ${index + 1}`}
                                                    value={row.minimum_quantity}
                                                    onChange={(event) => updateRow(row.id, 'minimum_quantity', event.target.value)}
                                                />
                                                {errors[`items.${index}.minimum_quantity`] && <div className="invalid-feedback">{errors[`items.${index}.minimum_quantity`]}</div>}
                                            </td>
                                            <td>
                                                <input
                                                    type="number"
                                                    className={`form-control form-control-sm ${errors[`items.${index}.maximum_quantity`] ? 'is-invalid' : ''}`}
                                                    min="1"
                                                    step="1"
                                                    aria-label={`Cantidad máxima ${index + 1}`}
                                                    value={row.maximum_quantity}
                                                    onChange={(event) => updateRow(row.id, 'maximum_quantity', event.target.value)}
                                                />
                                                {errors[`items.${index}.maximum_quantity`] && <div className="invalid-feedback">{errors[`items.${index}.maximum_quantity`]}</div>}
                                            </td>
                                            <td>
                                                <button
                                                    type="button"
                                                    className="btn btn-sm text-danger"
                                                    aria-label={`Eliminar insumo ${index + 1}`}
                                                    title="Eliminar fila de insumo"
                                                    onClick={() => removeRow(row.id)}
                                                >
                                                    <i className="bi bi-trash"></i>
                                                </button>
                                            </td>
                                        </tr>
                                    );
                                })}
                                {rows.length === 0 && (
                                    <tr><td colSpan="4" className="text-center text-muted py-3">Agrega al menos un ingrediente para continuar.</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    <div className="border rounded-3 p-3 mt-3 d-flex justify-content-between align-items-center">
                        <span className="fw-semibold">Costo teórico total</span>
                        <span className="fw-bold">{formatCurrency(theoreticalCost)}</span>
                    </div>
                </form>
            </Drawer>
        </MainLayout>
    );
}