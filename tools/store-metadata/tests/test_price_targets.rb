# frozen_string_literal: true

# ruby tools/store-metadata/tests/test_price_targets.rb - plain Ruby, no gems
require_relative "../price_targets"

def same(expected, actual, what)
  abort("#{what}: expected #{expected.inspect}, got #{actual.inspect}") unless expected == actual
end

pick = ->(points, target, limit = nil) { PriceTargets.nearest(points, Rational(target), limit: limit) { |p| Rational(p) } }
same("99.99", pick.call(%w[80 99.99 109.99], "100"), "the nearest price point")
same("99", pick.call(%w[99 101], "100"), "the lower of two equally near")
same("99.9", pick.call(%w[99.9 100], "100", Rational("99.9")), "a year never above 10 months")
same([9, 250_000_000], PriceTargets.money(Rational("9.25")), "units and nanos")
same(-20.0, PriceTargets.percent_from_euro("yearly", Rational(80), "1.666666666666666667"), "AUD 80")

prices = PriceTargets.load
same({ "monthly" => 6r, "yearly" => 60r }, prices["EUR"], "EUR")
same(60r, PriceTargets.of(prices, "USD", "USA")["yearly"], "the US")
same(64r, PriceTargets.of(prices, "USD", "EC")["yearly"], "another dollar country")
prices.each { |currency, p| same(true, p["yearly"] <= p["monthly"] * 10 && p["yearly"] >= p["monthly"] * 9, "#{currency}: a year is 9-10 months") }

puts("price targets OK")
