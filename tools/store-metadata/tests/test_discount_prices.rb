# frozen_string_literal: true

# ruby tools/store-metadata/tests/test_discount_prices.rb - plain Ruby, no gems
require_relative "../discount_prices"

def same(expected, actual, what)
  abort("#{what}: expected #{expected.inspect}, got #{actual.inspect}") unless expected == actual
end

pick = ->(points, standard, percent) { DiscountPrices.highest_price_point(points, standard, percent) { |p| Rational(p) } }

same("48.0", pick.call(%w[39.99 48.0 48.49 60.0], "60.0", 20), "the exact price when Apple has it")
same("39.99", pick.call(%w[39.99 40.49 50.0], "50.0", 20), "else the nearest lower one")
same(nil, pick.call(%w[49.0 50.0], "50.0", 20), "never a higher one")
same("5.7", pick.call(%w[5.69 5.7 5.75], "6.0", 5), "no float rounding")

same([4, 800_000_000], DiscountPrices.scaled_money(6, 0, 20), "6 EUR")
same([5, 700_000_000], DiscountPrices.scaled_money(6, 0, 5), "6 EUR, 5 %")
same([47, 500_000_000], DiscountPrices.scaled_money(50, 0, 5), "50 GBP, 5 %")
same([23, 990_000_000], DiscountPrices.scaled_money(29, 990_000_000, 20), "29.99 rounds down")
same([142, 0], DiscountPrices.scaled_money(150, 0, 5), "150 CZK, 5 % - whole crowns")
same([6400, 0], DiscountPrices.scaled_money(8000, 0, 20), "8000 JPY")
same([0, 890_000_000], DiscountPrices.scaled_money(0, 990_000_000, 10), "below one unit")

puts("discount prices OK")
