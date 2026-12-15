# frozen_string_literal: true

# The price rule of the discounted memberships, shared by both stores (docs/features/mobile-apps/in-app-discounts.md
# "Adding a level"): in every country at least the promised percentage below the standard price there. Never a store's
# own conversion from one base price - Apple's gave Egypt 0 % and China 9 % for "20 % off".
module DiscountPrices
  module_function

  def target(standard, percent)
    Rational(standard.to_s) * (100 - percent) / 100
  end

  # Apple sells only at its own price points: the highest one that keeps the promise. nil = there is none
  def highest_price_point(points, standard, percent)
    limit = target(standard, percent)
    points.select { |point| yield(point).to_r <= limit }.max_by { |point| yield(point).to_r }
  end

  # Google takes any amount (units + nanos): rounded down to whole units where the standard price is a whole number of a
  # hundred or more (150 CZK, 8000 JPY), else to hundredths
  def scaled_money(units, nanos, percent)
    standard = Rational(units.to_i) + Rational(nanos.to_i, 1_000_000_000)
    step = nanos.to_i.zero? && units.to_i >= 100 ? 1 : 100
    cents = (target(standard, percent) * step).floor
    [cents / step, (cents % step) * (1_000_000_000 / step)]
  end

  def off(standard, price)
    ((1 - price.to_r / standard.to_r) * 100).to_f.round(1)
  end

  # rows = [[plan, country, currency, standard, price]] - equal ones in one line
  def print_table(rows)
    rows.group_by { |plan, _, currency, standard, price| [plan, currency, standard.to_r, price.to_r] }
        .sort_by { |(plan, currency, *), list| [plan, -list.size, currency] }
        .each do |(plan, currency, standard, price), list|
      countries = list.size > 4 ? "#{list.size} countries" : list.map { |row| row[1] }.join(", ")
      puts(format("%-8s %s %s -> %s  (-%s %%)  %s", plan, currency, decimal(standard), decimal(price), off(standard, price), countries))
    end
  end

  def decimal(number)
    format("%.2f", number.to_f)
  end
end
