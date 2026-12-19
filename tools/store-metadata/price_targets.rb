# frozen_string_literal: true

require "json"

# The price rule of the standard membership, shared by both stores (docs/features/mobile-apps/billing-runbook.md
# "Prices per country"): the amounts of membership_prices.json. Never a store's own conversion from one base price -
# Apple's sold a year in Australia for 48 EUR and in Switzerland for 43, Google's in Hungary for 77.
module PriceTargets
  EURO = { "monthly" => 6, "yearly" => 60 }.freeze
  # What Apple's price points allow stays inside (the US is not compared); more means a wrong amount or a currency that moved
  TOLERANCE = 8

  module_function

  def load(path = File.join(__dir__, "membership_prices.json"))
    JSON.parse(File.read(path)).reject { |key, _| key == "_" }
        .transform_values { |(monthly, yearly)| { "monthly" => Rational(monthly), "yearly" => Rational(yearly) } }
  end

  # The amounts of one country: the US (App Store "USA", Google Play "US") has its own, other dollar countries do not
  def of(targets, currency, country)
    targets.fetch(currency == "USD" && %w[US USA].include?(country) ? "USD in the US" : currency)
  end

  # Apple sells only at its own price points: the nearest one, the lower of two equally near. limit: never above it
  def nearest(points, target, limit: nil)
    points.select { |point| limit.nil? || yield(point).to_r <= limit }
          .min_by { |point| [(yield(point).to_r - target).abs, yield(point).to_r] }
  end

  def percent_from_euro(plan, price, rate)
    ((price.to_r / Rational(rate.to_s) / EURO.fetch(plan) - 1) * 100).to_f.round(1)
  end

  def money(price)
    [price.floor, ((price - price.floor) * 1_000_000_000).to_i]
  end
end
