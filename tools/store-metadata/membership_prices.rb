# frozen_string_literal: true

# Sets what NEW subscribers pay for the membership in every country to membership_prices.json, and the discounted
# memberships (.d5 - .d99) to at least their percentage below it. Existing subscribers keep their price: Google leaves
# them on it by itself, Apple is told to (a lower price reaches Apple's subscribers too, at their next renewal).
#
#   ASC_API_KEY_JSON=<key.json>    bundle exec ruby membership_prices.rb apple                  # dry run: every price
#   ASC_API_KEY_JSON=<key.json>    bundle exec ruby membership_prices.rb apple --write [--start 2026-12-22] [--only AUS]
#   SUPPLY_JSON_KEY_DATA=<json>    bundle exec ruby membership_prices.rb play  [--write] [--only AU]
#
# Run through .github/workflows/store-prices.yml. Running it again changes only what is not right yet.

require "date"
require_relative "discounts"
require_relative "price_targets"

module PriceReport
  # rows = [[product, plan, country, currency, now, after]]; only the standard membership is compared with the euro
  def self.check(rows, standard)
    rates = JSON.parse(Net::HTTP.get(URI("https://open.er-api.com/v6/latest/EUR"))).fetch("rates")
    wrong = []
    rows.group_by { |product, plan, _, currency, now, after| [product, plan, currency, now, after] }
        .sort_by { |(product, plan, currency, *), _| [product, plan, currency] }
        .each do |(product, plan, currency, now, after), list|
      countries = list.size > 6 ? "#{list.size} countries" : list.map { |row| row[2] }.join(", ")
      off = standard.include?(product) ? PriceTargets.percent_from_euro(plan, after, rates.fetch(currency)) : nil
      us = list.all? { |row| %w[US USA].include?(row[2]) } # the web's price, whatever the dollar does
      wrong << "#{currency} #{after.to_f} (#{off} %)" if off && !us && off.abs > PriceTargets::TOLERANCE
      puts(format("%-46s %s %12s -> %12s %s %s  %s", product, currency, DiscountPrices.decimal(now), DiscountPrices.decimal(after),
                  off ? format("%+5.1f %%", off) : "       ", now == after ? "same  " : "CHANGE", countries))
    end
    puts("#{rows.count { |row| row[4] != row[5] }} of #{rows.size} prices change")
    abort("Too far from 6 / 60 EUR: #{wrong.join(", ")}") unless wrong.empty?
  end
end

class ApplePrices < Apple
  DEFAULT_START = (Date.today + 2).to_s

  def initialize(write, only, start)
    super(0, write)
    @only = only
    @start = start
  end

  def run
    targets = PriceTargets.load
    by_product = list("/v1/apps/#{APPLE_APP_ID}/subscriptionGroups?limit=50")
                 .flat_map { |g| list("/v1/subscriptionGroups/#{g["id"]}/subscriptions?limit=50") }
                 .to_h { |s| [s["attributes"]["productId"], s["id"]] }
    @scheduled = {}
    @start_days = []
    changes = {}
    rows = []
    standard = {}
    APPLE_STANDARD.keys.sort.each do |plan| # monthly first: a year costs at most 10 months
      product = APPLE_STANDARD.fetch(plan)[:product]
      prices = wanted(product, by_product.fetch(product))
      changes[product] = pick(by_product.fetch(product), prices) do |points, country|
        limit = plan == "yearly" ? standard["monthly"].fetch(country) * 10 : nil
        PriceTargets.nearest(points, PriceTargets.of(targets, prices[country][:currency], country).fetch(plan), limit: limit) { |p| amount(p) }
      end
      standard[plan] = changes[product].transform_values { |change| change[:after] }
      rows.concat(rows_of(product, plan, changes[product]))

      by_product.keys.grep(/\A#{Regexp.escape(product)}\.d\d+\z/).sort.each do |discounted|
        percent = discounted[/\d+\z/].to_i
        changes[discounted] = pick(by_product.fetch(discounted), wanted(discounted, by_product.fetch(discounted))) do |points, country|
          DiscountPrices.highest_price_point(points, standard[plan].fetch(country), percent) { |p| amount(p) }
        end
        rows.concat(rows_of(discounted, plan, changes[discounted]))
      end
    end
    PriceReport.check(rows, APPLE_STANDARD.values.map { |info| info[:product] })
    # Apple keeps one planned price per country and answers 409 to a second one: nothing is written then
    clash = changes.flat_map do |product, list|
      list.select { |country, change| (planned = @scheduled.dig(product, country)) && planned != change[:after] }
          .map { |country, _| "#{product} #{country}" }
    end
    puts("planned before with another amount, delete in App Store Connect first: #{clash.join(", ")}") unless clash.empty?
    # A repeated run joins the day of the first one, or the discounts would start on another day than the standard price
    planned = @start_days.uniq
    ready = rows.count { |product, _, country, _, _, after| @scheduled.dig(product, country) == after }
    puts("#{ready} of them are planned already")
    puts("new prices start on #{planned.first || @start || DEFAULT_START}#{" (already planned)" if planned.any?}")
    return puts("dry run: nothing was changed") unless @write

    abort("nothing was changed") unless clash.empty?
    abort("Prices are planned for several days: #{planned.join(", ")}") if planned.size > 1
    abort("Prices are already planned for #{planned.first}, not #{@start}") if planned.any? && @start && planned.first != @start
    @start = planned.first || @start || DEFAULT_START
    # A run that stops half way must not leave a discount above its price either: cheaper discounts, standard, dearer discounts
    standards, discounts = changes.partition { |product, _| APPLE_STANDARD.values.any? { |info| info[:product] == product } }
    cheaper = ->(_, change) { change[:after] < change[:now] }
    discounts.each { |product, list| apply(product, by_product.fetch(product), list.select(&cheaper)) }
    standards.each { |product, list| apply(product, by_product.fetch(product), list) }
    discounts.each { |product, list| apply(product, by_product.fetch(product), list.reject(&cheaper)) }
  end

  private

  # What a new subscriber pays today; a price planned for later is remembered aside
  def wanted(product, id)
    prices = current_prices(id)
    unknown = @only - prices.keys
    abort("#{product} is not sold in #{unknown.join(", ")}") unless unknown.empty?
    today = Time.now.utc.strftime("%Y-%m-%d")
    days = list("/v1/subscriptions/#{id}/prices?limit=200").reject { |p| p["attributes"]["preserved"] }
                                                           .filter_map { |p| p["attributes"]["startDate"] }.select { |day| day > today }
    @start_days.concat(days)
    @scheduled[product] = days.empty? ? {} : current_prices(id, scheduled: true).reject { |c, p| p[:price] == prices.dig(c, :price) }
                                                                              .transform_values { |p| p[:price] }
    @only.empty? ? prices : prices.slice(*@only)
  end

  def amount(point)
    Rational(point["attributes"]["customerPrice"])
  end

  def pick(id, prices)
    points = prices.keys.each_slice(10).flat_map do |countries|
      list("/v1/subscriptions/#{id}/pricePoints?filter[territory]=#{countries.join(",")}&include=territory&limit=8000")
    end
    by_country = points.group_by { |p| p["relationships"]["territory"]["data"]["id"] }
    prices.to_h do |country, now|
      point = yield(by_country.fetch(country), country) || abort("No price point in #{country}")
      [country, { point: point["id"], currency: now[:currency], now: now[:price], after: amount(point) }]
    end
  end

  def rows_of(product, plan, list)
    list.map { |country, change| [product, plan, country, change[:currency], change[:now], change[:after]] }
  end

  def apply(product, id, list)
    changed = list.reject { |country, change| change[:now] == change[:after] || @scheduled.dig(product, country) }
    return if changed.empty?

    before = current_prices(id, scheduled: true)
    changed.each_slice(50) do |slice|
      set_prices(id, slice.map { |country, change| [country, { "id" => change[:point] }] }) do |country|
        { startDate: @start, preserveCurrentPrice: list[country][:after] > list[country][:now] }
      end
    end
    after = current_prices(id, scheduled: true)
    wrong = list.reject { |country, change| after.dig(country, :price) == change[:after] }.keys
    abort("#{product}: not the new price in #{wrong.join(", ")}") unless wrong.empty?
    others = (before.keys | after.keys).reject { |country| changed.key?(country) || before[country] == after[country] }
    abort("#{product}: the price also changed in #{others.join(", ")}") unless others.empty?
    puts("#{product}: #{changed.size} prices from #{@start}, all #{list.size} read back")
  end
end

class PlayPrices < Play
  def initialize(write, only)
    super(0, write)
    @only = only
  end

  def run
    targets = PriceTargets.load
    page = @service.list_monetization_subscriptions(PACKAGE, page_size: 100)
    abort("More than one page of subscriptions") unless page.next_page_token.to_s.empty?
    products = page.subscriptions.select { |s| s.product_id == PLAY_STANDARD || s.product_id.match?(/\A#{PLAY_STANDARD}\.d\d+\z/) }
    rows = []
    products.each { |product| product.base_plans.each { |plan| reprice(product.product_id, plan, targets, rows) } }
    unknown = @only - rows.map { |row| row[2] }
    abort("Not sold in #{unknown.join(", ")}") unless unknown.empty?
    PriceReport.check(rows, [PLAY_STANDARD])
    return puts("dry run: nothing was changed") unless @write

    one = @api::Money.new(currency_code: "EUR", units: 1, nanos: 0)
    version = @service.convert_monetization_region_prices(PACKAGE, @api::ConvertRegionPricesRequest.new(price: one)).region_version.version
    # Never a moment when a discounted membership costs more than it may: first every discount that gets cheaper, then the
    # standard membership, then the discounts that get dearer
    discounted, standard = products.partition { |product| product.product_id != PLAY_STANDARD }
    discounted.each { |product| save(product, rows, version) { |row| [row[4], row[5]].min } }
    standard.each { |product| save(product, rows, version) { |row| row[5] } }
    discounted.each { |product| save(product, rows, version) { |row| row[5] } }
  rescue Google::Apis::Error => e
    abort("Google Play answered #{e.status_code}: #{e.message} #{e.body.to_s[0, 800]}")
  end

  private

  def reprice(product, plan, targets, rows)
    percent = product[/\.d(\d+)\z/, 1].to_i
    price = lambda do |currency, country|
      units, nanos = PriceTargets.money(PriceTargets.of(targets, currency, country).fetch(plan.base_plan_id))
      units, nanos = DiscountPrices.scaled_money(units, nanos, percent) if percent.positive?
      @api::Money.new(currency_code: currency, units: units, nanos: nanos)
    end
    plan.regional_configs.each do |config|
      next unless config.price && (@only.empty? || @only.include?(config.region_code))

      after = price.call(config.price.currency_code, config.region_code)
      rows << [product, plan.base_plan_id, config.region_code, after.currency_code, amount(config.price), amount(after)]
    end
    return unless plan.other_regions_config && @only.empty?

    # Countries Google Play may open later
    { "USD" => plan.other_regions_config.usd_price, "EUR" => plan.other_regions_config.eur_price }.each do |currency, now|
      rows << [product, plan.base_plan_id, "new #{currency}", currency, amount(now), amount(price.call(currency, nil))]
    end
  end

  # The product as it is live, with only the prices changed; nothing is sent when they are right already
  def save(product, rows, version)
    id = product.product_id
    wanted = rows.select { |row| row[0] == id }.to_h { |row| [[row[1], row[2]], yield(row)] }
    live = @service.get_monetization_subscription(PACKAGE, id)
    return if differing(live, wanted).empty?

    prices_of(live).each do |key, (_, setter)|
      setter.call(wanted[key]) if wanted.key?(key)
    end
    @service.patch_monetization_subscription(PACKAGE, id, live, update_mask: "basePlans", regions_version_version: version)
    after = @service.get_monetization_subscription(PACKAGE, id)
    wrong = differing(after, wanted)
    abort("#{id}: not the new price in #{wrong.map(&:last).uniq.join(", ")}") unless wrong.empty?
    puts("#{id}: #{wanted.size} prices read back (#{after.base_plans.map { |plan| "#{plan.base_plan_id} #{plan.state}" }.join(", ")})")
  end

  def differing(product, wanted)
    prices = prices_of(product)
    wanted.reject { |key, price| prices.fetch(key).first == price }.keys
  end

  # [plan, country] => [amount, setter]
  def prices_of(product)
    product.base_plans.flat_map do |plan|
      places = plan.regional_configs.select(&:price).map { |config| [config.region_code, config, :price] }
      other = plan.other_regions_config
      places += [["new USD", other, :usd_price], ["new EUR", other, :eur_price]] if other
      places.map do |country, holder, field|
        money = holder.public_send(field)
        setter = lambda do |price|
          units, nanos = PriceTargets.money(price)
          holder.public_send("#{field}=", @api::Money.new(currency_code: money.currency_code, units: units, nanos: nanos))
        end
        [[plan.base_plan_id, country], [amount(money), setter]]
      end
    end.to_h
  end
end

if $PROGRAM_NAME == __FILE__
  store = ARGV.shift
  write = false
  only = []
  start = nil
  OptionParser.new do |o|
    o.on("--write") { write = true }
    o.on("--only LIST") do |list|
      only = list.split(/[ ,]+/).reject(&:empty?)
      abort("--only without a country") if only.empty? # never all of them by mistake
    end
    o.on("--start DATE") { |date| start = Date.iso8601(date).to_s }
  end.parse!(ARGV)
  abort("usage: membership_prices.rb apple|play [--write] [--only COUNTRIES] [--start DATE]") unless %w[apple play].include?(store)

  (store == "apple" ? ApplePrices.new(write, only, start) : PlayPrices.new(write, only)).run
end
