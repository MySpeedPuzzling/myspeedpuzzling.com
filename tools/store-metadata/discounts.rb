# frozen_string_literal: true

# Creates the two store products of one discount level (docs/features/mobile-apps/in-app-discounts.md "Adding a level")
# as DRAFTS, copied from the standard membership: names, countries, and in every country a price at least the promised
# percentage lower. It never submits, activates or puts anything on sale, and never changes a product that is past draft.
#
#   ASC_API_KEY_JSON=<key.json>    bundle exec ruby discounts.rb apple --percent 20            # dry run: every price
#   ASC_API_KEY_JSON=<key.json>    bundle exec ruby discounts.rb apple --percent 20 --write    # create / complete the drafts
#   SUPPLY_JSON_KEY_DATA=<json>    bundle exec ruby discounts.rb play  --percent 20 [--write]
#
# Run through .github/workflows/store-discounts.yml. Needs Ruby gems of the Gemfile next to it; the keys are never printed.

require "json"
require "net/http"
require "optparse"
require_relative "discount_prices"

APPLE_APP_ID = "6841723655"
PACKAGE = "com.myspeedpuzzling.app"
APPLE_STANDARD = {
  "yearly" => { product: "com.myspeedpuzzling.membership.yearly", period: "ONE_YEAR", level: 1 },
  "monthly" => { product: "com.myspeedpuzzling.membership.monthly", period: "ONE_MONTH", level: 2 },
}.freeze
PLAY_STANDARD = "membership"

class Apple
  HOST = "api.appstoreconnect.apple.com"
  DRAFT_STATES = %w[MISSING_METADATA READY_TO_SUBMIT].freeze

  def initialize(percent, write)
    require "spaceship"
    Spaceship::ConnectAPI.token = Spaceship::ConnectAPI::Token.from_json_file(ENV.fetch("ASC_API_KEY_JSON"))
    @percent = percent
    @write = write
  end

  def run
    groups = list("/v1/apps/#{APPLE_APP_ID}/subscriptionGroups?limit=50")
    subscriptions = groups.flat_map do |group|
      list("/v1/subscriptionGroups/#{group["id"]}/subscriptions?limit=50").map { |s| s.merge("group" => group["id"]) }
    end
    by_product = subscriptions.to_h { |s| [s["attributes"]["productId"], s] }
    standard = APPLE_STANDARD.transform_values { |plan| by_product.fetch(plan[:product]) }
    drafts = APPLE_STANDARD.transform_values { |plan| by_product["#{plan[:product]}.d#{@percent}"] }

    drafts.each_value do |draft|
      next if draft.nil? || DRAFT_STATES.include?(draft["attributes"]["state"])

      abort("#{draft["attributes"]["productId"]} is #{draft["attributes"]["state"]} - only a draft is ever changed here")
    end

    prices = standard.transform_values { |s| current_prices(s["id"]) }
    planned = standard.reject { |plan, s| current_prices(s["id"], scheduled: true) == prices[plan] }.keys
    abort("A new #{planned.join(" and ")} price starts soon (Store prices) - run this after it does") unless planned.empty?
    # Price points belong to one subscription: those of the standard one serve the dry run
    chosen = standard.to_h { |plan, s| [plan, choose(drafts[plan] || s, prices[plan])] }
    rows = chosen.flat_map do |plan, list|
      list.map { |country, point| [plan, country, prices[plan][country][:currency], prices[plan][country][:price], Rational(point["attributes"]["customerPrice"])] }
    end
    DiscountPrices.print_table(rows)
    drafts.each { |plan, draft| puts("#{plan}: #{draft ? "draft exists (#{draft["id"]}, #{draft["attributes"]["state"]})" : "does not exist yet"}") }
    return puts("dry run: nothing was changed") unless @write

    group = draft_group(groups, standard["yearly"]["group"], drafts)
    APPLE_STANDARD.each { |plan, info| complete(plan, info, group, standard[plan], drafts[plan], prices[plan]) }
    puts("Left for a person: the review screenshot of both products, then \"Add for Review\" with the group.")
  end

  private

  def draft_group(groups, standard_group, drafts)
    name = "Membership #{@percent} % off"
    id = drafts.values.compact.first&.fetch("group") || groups.find { |g| g["attributes"]["referenceName"] == name }&.fetch("id")
    abort("The draft products are in the standard group") if id == standard_group
    id ||= create("subscriptionGroups", { referenceName: name }, app: ["apps", APPLE_APP_ID])["id"]
    copy_texts("subscriptionGroup", standard_group, id, %w[name customAppName locale])
    puts("group \"#{name}\": #{id}")
    id
  end

  def complete(plan, info, group, standard, draft, standard_prices)
    if draft.nil?
      attributes = {
        name: "#{plan.capitalize} #{@percent} % off", productId: "#{info[:product]}.d#{@percent}",
        subscriptionPeriod: info[:period], groupLevel: info[:level], familySharable: false,
      }
      draft = create("subscriptions", attributes, group: ["subscriptionGroups", group])
    end
    id = draft["id"]
    copy_texts("subscription", standard["id"], id, %w[name description locale])

    availability = request(Net::HTTP::Get, "/v1/subscriptions/#{standard["id"]}/subscriptionAvailability")["data"]["id"]
    territories = list("/v1/subscriptionAvailabilities/#{availability}/availableTerritories?limit=200").map { |t| t["id"] }
    request(Net::HTTP::Post, "/v1/subscriptionAvailabilities", data: {
      type: "subscriptionAvailabilities", attributes: { availableInNewTerritories: true },
      relationships: {
        subscription: { data: { type: "subscriptions", id: id } },
        availableTerritories: { data: territories.map { |t| { type: "territories", id: t } } },
      }
    })

    points = choose(draft, standard_prices)
    now = current_prices(id)
    changed = points.reject { |country, point| now[country] && now[country][:price] == Rational(point["attributes"]["customerPrice"]) }
    changed.each_slice(50) { |slice| set_prices(id, slice) }

    after = current_prices(id)
    wrong = standard_prices.select { |country, standard_price| after[country].nil? || after[country][:price] > DiscountPrices.target(standard_price[:price], @percent) }
    abort("#{plan}: no or too high a price in #{wrong.keys.join(", ")}") unless wrong.empty?
    puts("#{plan}: #{id}, #{territories.size} countries, #{changed.size} prices set, all #{after.size} read back and at least #{@percent} % lower")
  end

  # The block gives the attributes of one country's price; without it the price has no start day (a draft)
  def set_prices(id, slice)
    included = slice.each_with_index.map do |(country, point), i|
      {
        type: "subscriptionPrices", id: "${price#{i}}", attributes: block_given? ? yield(country) : { startDate: nil },
        relationships: {
          subscription: { data: { type: "subscriptions", id: id } },
          territory: { data: { type: "territories", id: country } },
          subscriptionPricePoint: { data: { type: "subscriptionPricePoints", id: point["id"] } },
        }
      }
    end
    request(Net::HTTP::Patch, "/v1/subscriptions/#{id}", data: {
      type: "subscriptions", id: id,
      relationships: { prices: { data: included.map { |p| { type: p[:type], id: p[:id] } } } }
    }, included: included)
  end

  # country => the highest price point that keeps the promise
  def choose(subscription, standard_prices)
    points = standard_prices.keys.each_slice(10).flat_map do |countries|
      list("/v1/subscriptions/#{subscription["id"]}/pricePoints?filter[territory]=#{countries.join(",")}&include=territory&limit=8000")
    end
    by_country = points.group_by { |p| p["relationships"]["territory"]["data"]["id"] }
    standard_prices.to_h do |country, standard|
      point = DiscountPrices.highest_price_point(by_country.fetch(country), standard[:price], @percent) { |p| Rational(p["attributes"]["customerPrice"]) }
      abort("No price point in #{country} at least #{@percent} % below #{standard[:price].to_f}") if point.nil?
      [country, point]
    end
  end

  # country => {price:, currency:} for a new subscriber today; scheduled: after every planned price change
  def current_prices(id, scheduled: false)
    included = []
    prices = list("/v1/subscriptions/#{id}/prices?include=subscriptionPricePoint,territory&limit=200", included: included)
    known = included.to_h { |i| [[i["type"], i["id"]], i["attributes"]] }
    today = Time.now.utc.strftime("%Y-%m-%d")
    # Today's price is already "preserved" while a higher one is planned; once that starts, the later start day wins
    prices.select { |p| p["attributes"]["startDate"].nil? || scheduled || p["attributes"]["startDate"] <= today }
          .sort_by { |p| [p["attributes"]["startDate"].to_s, p["attributes"]["preserved"] ? 0 : 1] }
          .to_h do |p|
      country = p["relationships"]["territory"]["data"]["id"]
      point = known.fetch(["subscriptionPricePoints", p["relationships"]["subscriptionPricePoint"]["data"]["id"]])
      [country, { price: Rational(point["customerPrice"]), currency: known.fetch(["territories", country])["currency"] }]
    end
  end

  def copy_texts(kind, from, to, fields)
    path = "#{kind}Localizations"
    texts = ->(id) { list("/v1/#{kind}s/#{id}/#{path}?limit=50").map { |l| l["attributes"].slice(*fields) } }
    existing = texts.call(to).map { |l| l["locale"] }
    texts.call(from).reject { |l| existing.include?(l["locale"]) }.each do |attributes|
      create(path, attributes.compact, kind.to_sym => ["#{kind}s", to])
    end
  end

  def create(type, attributes, relationships)
    links = relationships.transform_values { |(linked, id)| { data: { type: linked, id: id } } }
    request(Net::HTTP::Post, "/v1/#{type}", data: { type: type, attributes: attributes, relationships: links })["data"]
  end

  def list(path, included: [])
    items = []
    while path
      page = request(Net::HTTP::Get, path)
      items.concat(page["data"])
      included.concat(page["included"] || [])
      following = page.dig("links", "next")
      path = following && URI(following).request_uri
    end
    items
  end

  def request(verb, path, **body)
    request = verb.new(path.gsub("[", "%5B").gsub("]", "%5D"), "Content-Type" => "application/json")
    request.body = JSON.generate(body) unless body.empty?
    response = nil
    5.times do |attempt|
      sleep(5 * attempt)
      Spaceship::ConnectAPI.token.refresh! if attempt.positive? || Spaceship::ConnectAPI.token.expired?
      request["Authorization"] = "Bearer #{Spaceship::ConnectAPI.token.text}"
      response = Net::HTTP.start(HOST, 443, use_ssl: true, read_timeout: 120) { |http| http.request(request) }
      # A 401 (seen once in the middle of a run) and a 429 were refused before anything ran: safe to repeat for a write too
      break unless %w[401 429].include?(response.code) || (verb == Net::HTTP::Get && %w[500 502 503 504].include?(response.code))
    end
    abort("App Store Connect answered #{response.code} to #{verb::METHOD} #{path}: #{response.body.to_s[0, 800]}") unless response.is_a?(Net::HTTPSuccess)
    response.body.to_s.empty? ? {} : JSON.parse(response.body)
  end
end

class Play
  def initialize(percent, write)
    require "google/apis/androidpublisher_v3"
    require "googleauth"
    require "stringio"
    @api = Google::Apis::AndroidpublisherV3
    @service = @api::AndroidPublisherService.new
    @service.authorization = Google::Auth::ServiceAccountCredentials.make_creds(
      json_key_io: StringIO.new(ENV.fetch("SUPPLY_JSON_KEY_DATA")), scope: "https://www.googleapis.com/auth/androidpublisher"
    )
    @percent = percent
    @write = write
  end

  def run
    product = "#{PLAY_STANDARD}.d#{@percent}"
    standard = @service.get_monetization_subscription(PACKAGE, PLAY_STANDARD)
    rows = []
    plans = standard.base_plans.select { |p| %w[monthly yearly].include?(p.base_plan_id) && p.state == "ACTIVE" }.map { |p| discounted(p, rows) }
    abort("Expected the active base plans monthly and yearly, got #{plans.map(&:base_plan_id).inspect}") unless plans.size == 2
    DiscountPrices.print_table(rows)

    existing = begin
      @service.get_monetization_subscription(PACKAGE, product)
    rescue Google::Apis::ClientError => e
      raise unless e.status_code == 404
    end
    if existing
      return puts("#{product} exists (#{existing.base_plans.to_a.map { |p| "#{p.base_plan_id} #{p.state}" }.join(", ")}) - left as it is")
    end
    puts("#{product} does not exist yet")
    return puts("dry run: nothing was changed") unless @write

    one = @api::Money.new(currency_code: "EUR", units: 1, nanos: 0)
    version = @service.convert_monetization_region_prices(PACKAGE, @api::ConvertRegionPricesRequest.new(price: one)).region_version.version
    created = @service.create_monetization_subscription(
      PACKAGE,
      @api::Subscription.new(
        package_name: PACKAGE, product_id: product, listings: standard.listings, base_plans: plans,
        tax_and_compliance_settings: standard.tax_and_compliance_settings
      ),
      product_id: product, regions_version_version: version
    )
    puts("created #{product}: #{created.base_plans.map { |p| "#{p.base_plan_id} #{p.state}" }.join(", ")}")
    puts("Left for a person: activate both base plans in Play Console, once discounts may go on sale.")
  rescue Google::Apis::Error => e
    abort("Google Play answered #{e.status_code}: #{e.message} #{e.body.to_s[0, 800]}")
  end

  private

  # No offers: a discounted membership has no trial
  def discounted(plan, rows)
    regions = plan.regional_configs.map do |config|
      price = money(config.price)
      rows << [plan.base_plan_id, config.region_code, price.currency_code, amount(config.price), amount(price)]
      @api::RegionalBasePlanConfig.new(region_code: config.region_code, new_subscriber_availability: config.new_subscriber_availability, price: price)
    end
    other = plan.other_regions_config && @api::OtherRegionsBasePlanConfig.new(
      usd_price: money(plan.other_regions_config.usd_price), eur_price: money(plan.other_regions_config.eur_price),
      new_subscriber_availability: plan.other_regions_config.new_subscriber_availability
    )
    renewing = plan.auto_renewing_base_plan_type.dup
    renewing.legacy_compatible_subscription_offer_id = nil
    @api::BasePlan.new(
      base_plan_id: plan.base_plan_id, auto_renewing_base_plan_type: renewing,
      regional_configs: regions, other_regions_config: other
    )
  end

  def money(standard)
    units, nanos = DiscountPrices.scaled_money(standard.units, standard.nanos, @percent)
    @api::Money.new(currency_code: standard.currency_code, units: units, nanos: nanos)
  end

  def amount(money)
    Rational(money.units.to_i) + Rational(money.nanos.to_i, 1_000_000_000)
  end
end

# Also loaded by membership_prices.rb for the two clients
if $PROGRAM_NAME == __FILE__
  store = ARGV.shift
  percent = nil
  write = false
  OptionParser.new do |o|
    o.on("--percent N", Integer) { |n| percent = n }
    o.on("--write") { write = true }
  end.parse!(ARGV)
  abort("usage: discounts.rb apple|play --percent 1..99 [--write]") unless %w[apple play].include?(store) && (1..99).cover?(percent)

  (store == "apple" ? Apple : Play).new(percent, write).run
end
