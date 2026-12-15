/**
 * Публичные цены новогодней акции.
 * Включаются только сборкой preview с PUBLIC_NY_PRICES=true.
 * По умолчанию, в том числе на kalerm.ru, остаются «Цена по запросу».
 */
export const promoPricesEnabled = import.meta.env.PUBLIC_NY_PRICES === 'true';

export interface PromoPrice {
  retail: string;
  current: string;
  retailAmount: number;
  currentAmount: number;
}

const money = new Intl.NumberFormat('ru-RU', {
  style: 'currency',
  currency: 'RUB',
  maximumFractionDigits: 0,
});

// Четыре модели из условий акции 1–30 декабря 2026 года.
const NY_PRICES: Record<string, { retail: number; current: number }> = {
  E30: { retail: 85055, current: 76550 },
  X580: { retail: 283516, current: 255164 },
  P700: { retail: 354396, current: 318956 },
  O203: { retail: 779670, current: 701703 },
};

export function getPromoPrice(model: string): PromoPrice | null {
  if (!promoPricesEnabled) return null;
  const price = NY_PRICES[model];
  if (!price) return null;
  return {
    retail: money.format(price.retail),
    current: money.format(price.current),
    retailAmount: price.retail,
    currentAmount: price.current,
  };
}
