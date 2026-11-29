import React, { useState } from 'react';
import MainLayout from '@/Layouts/MainLayout';
import Drawer from '@/Components/Drawer';
import CurrencyInput from '@/Components/CurrencyInput';
import { formatCurrency, cleanCurrency } from '@/Utils/Formatters';
import { Head, Link, useForm, router, usePage } from '@inertiajs/react';
import { confirmAction } from '@/Utils/Alerts';

import Pagination from '@/Components/Pagination';

export default function Index({ products }) {
    const { system_mode, manage_stock } = usePage().props;
    const isManageStock = String(manage_stock) !== 'false';
    const [showDrawer, setShowDrawer] = useState(false);
    const [editingProduct, setEditingProduct] = useState(null);
    const [selectedProducts, setSelectedProducts] = useState([]);
    const { data, setData, post, put, processing, errors, reset, transform, delete: destroy } = useForm({
        name: '',
        type: 'single',
        price: '',
        stock: '',
        purchase_unit: '',
        usage_unit: '',
        conversion_factor: '1',
        base_unit: '',
        usage_factor: '1',
        shelf_life_days: '',
    });

    // Search State
    const [searchQuery, setSearchQuery] = useState(new URLSearchParams(window.location.search).get('search') || '');
    const [isFocused, setIsFocused] = useState(false);

    const handleSearch = (query = searchQuery) => {
        router.get(
            route('product.index'),
            { search: query },
            { preserveState: true, preserveScroll: true, replace: true }
        );
    };

    const handleClear = () => {
        setSearchQuery('');
        handleSearch('');
    };

    const handleSelectAll = (e) => {
        if (e.target.checked) {
            setSelectedProducts(products.map(p => p.id));
        } else {
            setSelectedProducts([]);
        }
    };

    const handleSelectProduct = (productId) => {
        if (selectedProducts.includes(productId)) {
            setSelectedProducts(selectedProducts.filter(id => id !== productId));
        } else {
            setSelectedProducts([...selectedProducts, productId]);
        }
    };

    const handleDelete = async (id) => {
        const ok = await confirmAction({
            title: 'Inactivar Producto',
            category: 'Inactivación',
            message: '¿Confirma que desea inactivar este producto? Esta acción impedirá su venta en mostrador.',
            variant: 'danger',
            confirmText: 'Inactivar'
        });
        if (ok) {
            destroy(route('product.destroy', id), {
                preserveScroll: true,
                onSuccess: () => {
                    window.toast.success('Producto inactivado', 'El producto ha sido inactivado correctamente.');
                },
                onError: (errors) => {
                    window.toast.error('No se pudo inactivar', errors.product || 'Revisa el stock y las recetas activas relacionadas.');
                },
            });
        }
    };

    const openEditDrawer = (product) => {
        setEditingProduct(product);
        setData({
            name: product.name,
            type: product.type || 'single',
            price: product.price ? String(product.price) : '', // Ensure string for input
            stock: product.stock !== null ? parseFloat(product.stock) : '',
            purchase_unit: product.purchase_unit || '',
            usage_unit: product.usage_unit || '',
            conversion_factor: String(product.conversion_factor ?? 1),
            base_unit: product.base_unit || '',
            usage_factor: String(product.usage_factor ?? 1),
            shelf_life_days: product.shelf_life_days ? String(product.shelf_life_days) : '',
        });
        setShowDrawer(true);
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        setShowDrawer(false);

        transform((data) => ({
            ...data,
            price: cleanCurrency(data.price, ''),
            stock: editingProduct ? data.stock : (isManageStock ? data.stock : 0),
        }));

        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setEditingProduct(null);
                reset();
                window.toast.success(editingProduct ? 'Producto actualizado' : 'Producto guardado', 'La operación se realizó con éxito.');
            },
            onError: (errors) => {
                setShowDrawer(true);
                window.toast.error('Error', 'Ocurrió un error al guardar el producto.');
            }
        };

        if (editingProduct) {
            put(route('product.update', editingProduct.id), options);
        } else {
            post(route('product.store'), options);
        }
    };

    const handleCloseDrawer = () => {
        setShowDrawer(false);
        setEditingProduct(null);
        reset();
    };

    return (
        <MainLayout>
            <Head title="Inventario" />
            <div className="container-fluid pt-4 px-4">

                <div className="d-flex justify-content-between align-items-center mb-4">
                    <h4 className="mb-0 fw-bold">Inventario</h4>
                    <button
                        className="btn btn-primary rounded-pill px-3"
                        onClick={() => setShowDrawer(true)}
                    >
                        <i className="bi bi-plus-lg me-2"></i>Agregar Producto
                    </button>
                </div>

                <div className="card-minimal">
                    <div className="mb-4">
                        <div
                            className={`d-flex align-items-center rounded-3 ps-3 pe-2 py-0 transition-all bg-white ${isFocused ? 'border-primary ring-2 ring-primary-100' : ''}`}
                            style={{
                                transition: 'all 0.2s ease-in-out',
                                height: '38px' // Explicit height constraint for compacter look
                            }}
                        >
                            <i className={`bi bi-search me-2 transition-colors ${isFocused ? 'text-primary' : 'text-muted'}`}></i>
                            <input
                                type="text"
                                className="form-control border-0 bg-transparent shadow-none p-0 py-1"
                                placeholder="Buscar productos..."
                                style={{
                                    fontSize: '0.95rem'
                                }}
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                onFocus={() => setIsFocused(true)}
                                onBlur={() => setIsFocused(false)}
                                onKeyDown={(e) => e.key === 'Enter' && handleSearch()}
                            />
                            {searchQuery && (
                                <button
                                    className="btn btn-link text-decoration-none p-0 me-2 text-muted opacity-50 hover-opacity-100"
                                    type="button"
                                    onClick={handleClear}
                                    title="Limpiar búsqueda"
                                    style={{ border: 'none' }}
                                >
                                    <i className="bi bi-x-circle-fill" style={{ fontSize: '1rem' }}></i>
                                </button>
                            )}
                            <div className="vr mx-2 text-muted opacity-25" style={{ height: '20px' }}></div>
                            <button
                                className={`btn btn-link text-decoration-none px-2 fw-semibold transition-colors ${isFocused ? 'text-primary' : 'text-muted'}`}
                                type="button"
                                onClick={() => handleSearch()}
                                style={{ fontSize: '0.85rem' }}
                            >
                                BUSCAR
                            </button>
                        </div>
                    </div>
                    <div className="table-responsive">
                        <table className="table-minimal align-top">
                            <thead>
                                <tr>
                                    <th scope="col">Nombre</th>
                                    <th scope="col" className="text-end">Precio</th>
                                    {isManageStock && <th scope="col" className="text-end">Stock</th>}
                                    <th scope="col" className="text-center" style={{ width: '100px' }}>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                {products.data.map((product, index) => (
                                    <tr key={product.id}>
                                        <td className="fw-medium">
                                            <div className="d-flex align-items-center gap-2">
                                                {product.name}
                                                {product.type === 'supply' && (
                                                    <span className="badge bg-secondary-subtle text-secondary" style={{ fontSize: '0.65rem' }}>
                                                        {system_mode === 'normal' ? 'VENTA FIJA' : 'INSUMO'}
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="font-tabular fw-semibold text-end">
                                            {(product.type === 'single' || (product.type === 'supply' && system_mode === 'normal')) && product.price ? formatCurrency(product.price) : <span className="text-muted">-</span>}
                                        </td>

                                        {isManageStock && (
                                            <td className="text-end">
                                                {product.type === 'supply' && system_mode === 'normal' ? (
                                                    <span className="text-muted fst-italic">-</span>
                                                ) : (
                                                    <div className="d-flex flex-column align-items-end">
                                                        <div className="d-flex align-items-center gap-2 justify-content-end">
                                                            <span
                                                                className={`rounded-circle ${product.stock > 10 ? 'bg-success' : product.stock > 0 ? 'bg-warning' : 'bg-danger'}`}
                                                                style={{ width: '8px', height: '8px', display: 'inline-block' }}
                                                            ></span>
                                                            <span className="fw-medium">
                                                                {Number(product.stock).toLocaleString()} {product.base_unit || 'unidades'}
                                                            </span>
                                                        </div>
                                                    </div>
                                                )}
                                            </td>
                                        )}
                                        <td className="text-center">
                                            <div className="d-flex justify-content-center gap-1">
                                                <button
                                                    className="btn btn-sm text-muted me-1"
                                                    onClick={() => openEditDrawer(product)}
                                                    title="Editar"
                                                >
                                                    <i className="bi bi-pencil-square"></i>
                                                </button>
                                                <button
                                                    className="btn btn-sm text-danger"
                                                    onClick={() => handleDelete(product.id)}
                                                    title="Inactivar"
                                                >
                                                    <i className="bi bi-trash-fill"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {products.data.length === 0 && (
                                    <tr>
                                        <td colSpan={isManageStock ? "4" : "3"} className="text-center py-4 text-muted">
                                            No hay productos registrados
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
                        onPerPageChange={(newPerPage) => {
                            const url = new URL(window.location.href);
                            url.searchParams.set('per_page', newPerPage);
                            url.searchParams.set('page', 1);
                            router.get(url.toString(), {}, { preserveState: true, preserveScroll: true });
                        }}
                    />
                </div>
            </div>

            <Drawer
                isOpen={showDrawer}
                onClose={handleCloseDrawer}
                title={editingProduct ? 'Editar Producto' : 'Nuevo Producto'}
                footer={
                    <>
                        <button type="button" className="btn btn-light" onClick={handleCloseDrawer}>Cancelar</button>
                        <button type="button" className="btn btn-primary text-nowrap d-flex justify-content-center align-items-center" onClick={handleSubmit} disabled={processing}>
                            {editingProduct ? 'Actualizar Producto' : 'Guardar Producto'}
                        </button>
                    </>
                }
            >
                <form id="createProductForm" onSubmit={handleSubmit}>


                    <div className="mb-3">
                        <label htmlFor="name" className="form-label">Nombre del Producto</label>
                        <input
                            type="text"
                            className="form-control input-clean"
                            id="name"
                            required
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder="Ej. Hamburguesa Doble"
                        />
                    </div>

                    {(data.type === 'single' || (data.type === 'supply' && system_mode === 'normal')) && (
                        <div className="mb-3">
                            <label htmlFor="price" className="form-label">Precio de Venta</label>
                            <CurrencyInput
                                className="form-control input-clean"
                                id="price"
                                required
                                value={data.price}
                                onChange={(e) => setData('price', e.target.value)}
                                placeholder="$0,00"
                            />
                        </div>
                    )}

                    {data.type === 'supply' && (
                        <div className="border rounded-3 p-3 mb-3">
                            <h6 className="fw-semibold mb-1">Unidades y conversión</h6>
                            <p className="small text-muted mb-3">
                                Cantidad comprada × factor de compra × factor de uso = stock en unidad base. Los cambios se aplican a compras futuras.
                            </p>
                            <div className="row g-2">
                                <div className="col-6">
                                    <label htmlFor="purchase_unit" className="form-label">Unidad de compra</label>
                                    <input
                                        type="text"
                                        className="form-control input-clean"
                                        id="purchase_unit"
                                        maxLength="50"
                                        value={data.purchase_unit}
                                        onChange={(e) => setData('purchase_unit', e.target.value)}
                                        placeholder="Ej. bolsa"
                                    />
                                    {errors.purchase_unit && <div className="invalid-feedback d-block">{errors.purchase_unit}</div>}
                                </div>
                                <div className="col-6">
                                    <label htmlFor="conversion_factor" className="form-label">Unidades de uso por compra</label>
                                    <input
                                        type="number"
                                        className="form-control input-clean"
                                        id="conversion_factor"
                                        min="0.0001"
                                        max="999999.9999"
                                        step="0.0001"
                                        required
                                        value={data.conversion_factor}
                                        onChange={(e) => setData('conversion_factor', e.target.value)}
                                    />
                                    {errors.conversion_factor && <div className="invalid-feedback d-block">{errors.conversion_factor}</div>}
                                </div>
                                <div className="col-6">
                                    <label htmlFor="usage_unit" className="form-label">Unidad de uso</label>
                                    <input
                                        type="text"
                                        className="form-control input-clean"
                                        id="usage_unit"
                                        maxLength="50"
                                        value={data.usage_unit}
                                        onChange={(e) => setData('usage_unit', e.target.value)}
                                        placeholder="Ej. kilogramo"
                                    />
                                    {errors.usage_unit && <div className="invalid-feedback d-block">{errors.usage_unit}</div>}
                                </div>
                                <div className="col-6">
                                    <label htmlFor="usage_factor" className="form-label">Unidades base por unidad de uso</label>
                                    <input
                                        type="number"
                                        className="form-control input-clean"
                                        id="usage_factor"
                                        min="0.0001"
                                        max="999999.9999"
                                        step="0.0001"
                                        required
                                        value={data.usage_factor}
                                        onChange={(e) => setData('usage_factor', e.target.value)}
                                    />
                                    {errors.usage_factor && <div className="invalid-feedback d-block">{errors.usage_factor}</div>}
                                </div>
                                <div className="col-12">
                                    <label htmlFor="base_unit" className="form-label">Unidad base del stock</label>
                                    <input
                                        type="text"
                                        className="form-control input-clean"
                                        id="base_unit"
                                        maxLength="50"
                                        value={data.base_unit}
                                        onChange={(e) => setData('base_unit', e.target.value)}
                                        placeholder="Ej. gramo"
                                    />
                                    {errors.base_unit && <div className="invalid-feedback d-block">{errors.base_unit}</div>}
                                </div>
                            </div>
                        </div>
                    )}

                    {(data.type === 'single' || (data.type === 'supply' && system_mode !== 'normal')) && isManageStock && (
                        <div className="mb-3">
                            <label htmlFor="stock" className="form-label">
                                {editingProduct ? 'Stock actual' : 'Stock Inicial'}
                            </label>
                            <input
                                type="text"
                                className="form-control input-clean input-natural"
                                id="stock"
                                min="0"
                                required
                                disabled={Boolean(editingProduct)}
                                value={data.stock}
                                onChange={(e) => {
                                    const val = e.target.value.replace(/[^0-9]/g, '');
                                    if (val === '') {
                                        setData('stock', '');
                                    } else {
                                        setData('stock', parseInt(val));
                                    }
                                }}
                            />
                            {editingProduct && <div className="form-text">El stock se modifica mediante ingresos o movimientos de inventario.</div>}
                            {errors.stock && <div className="invalid-feedback d-block">{errors.stock}</div>}
                        </div>
                    )}

                    <div className="mb-3">
                        <label htmlFor="shelf_life_days" className="form-label">Vida útil para producción (días)</label>
                        <input
                            type="number"
                            className={`form-control input-clean ${errors.shelf_life_days ? 'is-invalid' : ''}`}
                            id="shelf_life_days"
                            min="1"
                            max="3650"
                            step="1"
                            value={data.shelf_life_days}
                            onChange={(e) => setData('shelf_life_days', e.target.value)}
                            placeholder="Ej. 5"
                        />
                        <div className="form-text">Se usa para calcular el vencimiento de cada lote elaborado.</div>
                        {errors.shelf_life_days && <div className="invalid-feedback d-block">{errors.shelf_life_days}</div>}
                    </div>


                </form>
            </Drawer>
        </MainLayout >
    );
}
