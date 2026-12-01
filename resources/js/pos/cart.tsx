import { createContext, useCallback, useContext, useMemo, useState, type ReactNode } from 'react';
import type { ProductUnit, Unit } from '../db/db';
import { parse, round, ZERO, type Dec } from '../lib/money';
import { uuid } from '../lib/uuid';

/** بند في السلة. السعر هو سعر الوحدة المخزن في المتصفح لحظة الإضافة. */
export interface CartLine {
  /** uuid البند، ويُرسل للخادم كما هو (items.*.uuid). */
  id: string;
  productId: number;
  productName: string;
  productUnit: ProductUnit;
  unit: Unit;
  quantity: Dec;
}

export const unitPrice = (l: CartLine): Dec => parse(l.productUnit.sale_price);
/** إجمالي البند مقرباً لمنزلتين بنفس طريقة الخادم: round2(الكمية × السعر). */
export const lineTotal = (l: CartLine): Dec => round(l.quantity.mul(unitPrice(l)));
/** الكمية بالوحدة الأساسية للمخزون (الصندوق = 10 كغم مثلاً). */
export const baseQuantity = (l: CartLine): Dec => l.quantity.mul(parse(l.productUnit.conversion_factor));
export const cartTotal = (lines: CartLine[]): Dec => lines.reduce((sum, l) => sum.add(lineTotal(l)), ZERO);

interface CartState {
  lines: CartLine[];
  total: Dec;
  /** نفس المنتج بنفس الوحدة يُدمج بزيادة الكمية بدل تكرار السطر. */
  add(line: Omit<CartLine, 'id'>): void;
  replace(id: string, line: Omit<CartLine, 'id'>): void;
  remove(id: string): void;
  clear(): void;
  /** كمية المنتج في السلة (لشارة البطاقة). */
  quantityOf(productId: number): Dec | null;
}

const CartContext = createContext<CartState | null>(null);

export function CartProvider({ children }: { children: ReactNode }) {
  const [lines, setLines] = useState<CartLine[]>([]);

  const add = useCallback((line: Omit<CartLine, 'id'>) => {
    setLines((current) => {
      const i = current.findIndex((l) => l.productUnit.id === line.productUnit.id);
      if (i === -1) return [...current, { ...line, id: uuid() }];
      const next = [...current];
      next[i] = { ...next[i], quantity: next[i].quantity.add(line.quantity) };
      return next;
    });
  }, []);

  const replace = useCallback((id: string, line: Omit<CartLine, 'id'>) => {
    setLines((current) => current.map((l) => (l.id === id ? { ...line, id } : l)));
  }, []);

  const remove = useCallback((id: string) => setLines((current) => current.filter((l) => l.id !== id)), []);
  const clear = useCallback(() => setLines([]), []);

  const value = useMemo<CartState>(
    () => ({
      lines,
      total: cartTotal(lines),
      add,
      replace,
      remove,
      clear,
      quantityOf: (productId) => {
        const mine = lines.filter((l) => l.productId === productId);
        return mine.length ? mine.reduce((s, l) => s.add(l.quantity), ZERO) : null;
      },
    }),
    [lines, add, replace, remove, clear],
  );

  return <CartContext.Provider value={value}>{children}</CartContext.Provider>;
}

export function useCart(): CartState {
  const ctx = useContext(CartContext);
  if (!ctx) throw new Error('useCart خارج CartProvider');
  return ctx;
}
