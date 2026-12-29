/**
 * Shared helper for purchase line-total input validation and reverse calculation
 * Used by Alpine cart and tests
 */

export const purchaseCalculatorHelper = {
  /**
   * Validate raw input string before parsing
   * Returns { isValid, error, numericValue }
   */
  validateLineTotalInput(rawValue) {
    // Blank input
    if (rawValue === null || rawValue === undefined || rawValue === '' || rawValue.trim() === '') {
      return { isValid: false, error: 'Total baris harus diisi.', numericValue: null };
    }

    // Check if input is numeric (before parsing)
    // Valid inputs: numbers with optional thousand separators (dots) and decimal comma
    // Examples: "1000", "1.000", "1.000,50", "1000,50"
    const cleaned = rawValue.toString().trim();

    // Only allow digits, commas, dots, and minus sign
    const validPattern = /^-?[\d.,]+$/;
    if (!validPattern.test(cleaned)) {
      return { isValid: false, error: 'Total baris harus berupa angka.', numericValue: null };
    }

    // Parse the value
    const numericValue = this.parseCurrencyInput(cleaned);

    // Check for negative (after parsing)
    if (numericValue < 0) {
      return { isValid: false, error: 'Total baris tidak boleh negatif.', numericValue: null };
    }

    return { isValid: true, error: null, numericValue };
  },

  /**
   * Parse Indonesian currency format
   * Handles: 1000, 1.000, 1.000,50, 1000,50
   * Returns numeric value, or 0 for invalid input
   */
  parseCurrencyInput(value) {
    if (value === null || value === undefined) return 0;
    const cleaned = value
        .toString()
        .replace(/[^0-9,.-]/g, '');
    const withoutThousands = cleaned.replace(/\./g, '');
    const normalized = withoutThousands.replace(',', '.');
    const parsed = parseFloat(normalized);
    return isNaN(parsed) ? 0 : parsed;
  },

  /**
   * Validate raw unit price input string before parsing
   * Returns { isValid, error, numericValue }
   */
  validateUnitPriceInput(rawValue) {
    if (rawValue === null || rawValue === undefined || rawValue === '' || rawValue.toString().trim() === '') {
      return { isValid: false, error: 'Harga satuan harus diisi.', numericValue: null };
    }

    const cleaned = rawValue.toString().trim();
    const validPattern = /^-?[\d.,]+$/;
    if (!validPattern.test(cleaned)) {
      return { isValid: false, error: 'Harga satuan harus berupa angka.', numericValue: null };
    }

    const numericValue = this.parseCurrencyInput(cleaned);
    if (!Number.isFinite(numericValue)) {
      return { isValid: false, error: 'Harga satuan tidak valid.', numericValue: null };
    }
    if (numericValue < 0) {
      return { isValid: false, error: 'Harga satuan tidak boleh negatif.', numericValue: null };
    }

    return { isValid: true, error: null, numericValue };
  },

  /**
   * Allocate DPP and tax from an exact committed total so DPP + tax === total.
   */
  allocateTaxFromTotal(totalAmount, taxRate) {
    const total = Math.round((Number(totalAmount) || 0) * 100) / 100;
    const rate = Number(taxRate) || 0;
    if (rate <= 0 || total <= 0) {
      return {
        total,
        subtotalBeforeTax: total,
        taxAmount: 0,
      };
    }

    const subtotalBeforeTax = Math.round((total / (1 + rate)) * 100) / 100;
    const taxAmount = Math.round((total - subtotalBeforeTax) * 100) / 100;
    return {
      total,
      subtotalBeforeTax,
      taxAmount,
    };
  },

  /**
   * Reverse-calculate unit price from total line amount
   * Matches window.purchaseCalculator.calculateItemSubtotalAndTax() contract.
   *
   * Total Baris is always the final line amount including tax, after line discount, before global discount/shipping.
   *
   * For isTaxIncluded === true:
   *   stored unit_price is gross/tax-inclusive
   *   forward: total = unitPrice (already includes tax in the stored price)
   *   reverse: effectivePrice = totalAmount / qty
   *
   * For isTaxIncluded === false:
   *   stored unit_price is net/tax-exclusive
   *   forward: total = (unitPrice * qty) * (1 + taxRate)
   *   reverse: effectivePrice = totalAmount / (1 + taxRate) / qty
   *
   * Then reverse any fixed or percentage line discount to derive stored unit_price.
   */
  calculateUnitPriceFromTotal(totalAmount, qty, discount, discountType, taxRate, isTaxIncluded) {
    const parsedQty = parseFloat(qty);
    const qtyEffective = Number.isFinite(parsedQty) && parsedQty > 0
      ? Math.round(parsedQty * 1000) / 1000
      : 1;

    // Calculate effective price per unit (after discount is applied)
    let effectivePrice;
    if (isTaxIncluded) {
      // Total already includes tax, and stored unit_price is gross (tax-inclusive)
      // total = unitPrice * qty, so effectivePrice = total / qty
      effectivePrice = totalAmount / qtyEffective;
    } else {
      // Total includes tax, but stored unit_price is net (tax-exclusive)
      // total = (unitPrice * qty) * (1 + taxRate)
      // So: unitPrice * qty = total / (1 + taxRate)
      // And: effectivePrice = total / (1 + taxRate) / qty
      effectivePrice = (totalAmount / (1 + taxRate)) / qtyEffective;
    }

    // Reverse the discount to get stored unit_price
    let basePrice = 0;
    if (discountType === 'percentage') {
      const pct = Math.min(100, Math.max(0, discount)) / 100;
      if (pct >= 1.0) {
        basePrice = 0;
      } else {
        basePrice = effectivePrice / (1 - pct);
      }
    } else {
      basePrice = effectivePrice + parseFloat(discount || 0);
    }

    return Math.round(basePrice * 100) / 100;
  },

  /**
   * Reconcile manual_line_total intent on subsequent pricing interactions in the Alpine cart.
   *
   * - Same-value quantity confirmation on a manual_line_total row preserves the exact committed total.
   * - An actual quantity change, or any discount, tax, tax-inclusion, or unit change transitions
   *   from manual_line_total to manual_unit_price and clears manual_line_total so forward calculation
   *   preserves the established entered unit price (e.g. 25,000 / 2 = 12,500 -> qty 3 yields 37,500).
   */
  reconcileManualTotalOnInputChange(item, changeType) {
    if (!item || item.pricing_intent !== 'manual_line_total') {
      return item;
    }

    if (changeType === 'quantity') {
      const currentQty = Math.round((parseFloat(item.quantity) || 0) * 1000) / 1000;
      const committedQty = item.committed_quantity !== undefined && item.committed_quantity !== null
        ? Math.round((parseFloat(item.committed_quantity) || 0) * 1000) / 1000
        : null;
      if (committedQty !== null && currentQty === committedQty) {
        return item;
      }
    }

    item.pricing_intent = 'manual_unit_price';
    item.manual_line_total = null;
    item.committed_quantity = null;
    return item;
  }
};

// Expose to global scope for Alpine components
if (typeof window !== 'undefined') {
  window.purchaseCalculatorHelper = purchaseCalculatorHelper;
}

export default purchaseCalculatorHelper;
