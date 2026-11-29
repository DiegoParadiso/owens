import React, { useRef, useLayoutEffect } from 'react';

export default function CurrencyInput({ value, onChange, className, placeholder = "$0,00", ...props }) {
    const inputRef = useRef(null);
    const cursorRef = useRef(null);

    const formatNumber = (n) => {
        const digits = n.replace(/\D/g, "").replace(/^0+(?=\d)/, "");
        return digits.replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    };

    // Convert raw JS/DB numbers (e.g. 1500.50) to ARS decimal comma while preserving ARS thousands dots.
    const normalizeToArsRaw = (val) => {
        if (val === "" || val === undefined || val === null) return "";
        if (typeof val === "number") {
            return String(val).replace(".", ",");
        }
        const str = String(val).trim();
        if (!str) return "";
        if (str.startsWith("$") || str.includes(",")) {
            return str;
        }
        const dotCount = (str.match(/\./g) || []).length;
        if (dotCount === 1 && /\.\d{1,2}$/.test(str)) {
            return str.replace(".", ",");
        }
        return str;
    };

    const formatCurrency = (val, blur = false) => {
        if (val === "" || val === undefined || val === null) { return ""; }

        const input_val = normalizeToArsRaw(val);
        if (!input_val) { return ""; }

        if (input_val.includes(",")) {
            const decimal_pos = input_val.indexOf(",");
            let left_side = formatNumber(input_val.substring(0, decimal_pos));
            let right_side = input_val.substring(decimal_pos + 1).replace(/\D/g, "");

            if (blur) {
                if (!left_side && !right_side) { return ""; }
                left_side = left_side || "0";
                right_side = (right_side + "00").substring(0, 2);
            } else {
                right_side = right_side.substring(0, 2);
            }

            return "$" + left_side + "," + right_side;
        }

        const formattedInt = formatNumber(input_val);
        if (!formattedInt) {
            return blur ? "" : "$";
        }
        return blur ? ("$" + formattedInt + ",00") : ("$" + formattedInt);
    };

    // Initialize display value if incoming value exists
    const getDisplayValue = (val) => {
        if (val === "" || val === undefined || val === null || val === 0) return "";
        if (String(val).startsWith('$')) return val;
        return formatCurrency(val, true);
    };

    const handleChange = (e) => {
        const input = e.target;
        let input_val = input.value;

        if (input_val === "") {
            cursorRef.current = null;
            onChange({ target: { value: "", name: props.name } });
            return;
        }

        const prev_display = String(getDisplayValue(value) || "");
        const original_len = input_val.length;
        const caret_pos = input.selectionStart ?? original_len;

        // Only turn a newly typed dot into a decimal comma; leave existing thousands dots untouched.
        if (!input_val.includes(",")) {
            const prev_dots = (prev_display.match(/\./g) || []).length;
            const curr_dots = (input_val.match(/\./g) || []).length;

            if (curr_dots > prev_dots) {
                if (caret_pos > 0 && input_val[caret_pos - 1] === ".") {
                    input_val =
                        input_val.substring(0, caret_pos - 1) +
                        "," +
                        input_val.substring(caret_pos);
                } else if (prev_display === "" && curr_dots === 1 && /\.\d{0,2}$/.test(input_val)) {
                    input_val = input_val.replace(".", ",");
                }
            }
        }

        const formatted_val = formatCurrency(input_val, false);
        const updated_len = formatted_val.length;
        const next_caret = updated_len - original_len + caret_pos;
        cursorRef.current = formatted_val.startsWith("$")
            ? Math.max(1, Math.min(formatted_val.length, next_caret))
            : Math.max(0, Math.min(formatted_val.length, next_caret));

        onChange({ target: { value: formatted_val, name: props.name } });
    };

    const handleBlur = (e) => {
        cursorRef.current = null;
        let val = e.target.value;
        if (val) {
            const formatted = formatCurrency(val, true);
            onChange({ target: { value: formatted, name: props.name } });
        }
        if (props.onBlur) props.onBlur(e);
    };

    // Restore cursor position after render
    useLayoutEffect(() => {
        if (inputRef.current && cursorRef.current !== null) {
            inputRef.current.setSelectionRange(cursorRef.current, cursorRef.current);
            cursorRef.current = null; // Reset after applying
        }
    }, [value]);

    return (
        <input
            {...props}
            ref={inputRef}
            type="text"
            className={className}
            value={getDisplayValue(value)}
            onChange={handleChange}
            onBlur={handleBlur}
            placeholder={placeholder}
            data-type="currency"
        />
    );
}
