# frozen_string_literal: true

# Every membership price a store holds, live and planned, as it answers it: CSV, nothing compared or changed. The second
# pair of eyes for membership_prices.rb (Store prices, mode `list`), so it leaves nothing out and decides nothing.
#
#   ASC_API_KEY_JSON=<key.json> bundle exec ruby price_list.rb apple
#   SUPPLY_JSON_KEY_DATA=<json> bundle exec ruby price_list.rb play

require_relative "discounts"

store = ARGV.shift
abort("usage: price_list.rb apple|play") unless %w[apple play].include?(store)

puts("CSV,store,product,plan,country,currency,price,starts,preserved,state")
if store == "apple"
  client = Apple.new(0, false)
  client.send(:list, "/v1/apps/#{APPLE_APP_ID}/subscriptionGroups?limit=50").each do |group|
    client.send(:list, "/v1/subscriptionGroups/#{group["id"]}/subscriptions?limit=50").each do |subscription|
      included = []
      prices = client.send(:list, "/v1/subscriptions/#{subscription["id"]}/prices?include=subscriptionPricePoint,territory&limit=200", included: included)
      known = included.to_h { |i| [[i["type"], i["id"]], i["attributes"]] }
      prices.each do |price|
        country = price["relationships"]["territory"]["data"]["id"]
        point = known.fetch(["subscriptionPricePoints", price["relationships"]["subscriptionPricePoint"]["data"]["id"]])
        id = subscription["attributes"]["productId"]
        puts(["CSV", "apple", id, id[/monthly|yearly/], country, known.fetch(["territories", country])["currency"], point["customerPrice"],
              price["attributes"]["startDate"], price["attributes"]["preserved"], subscription["attributes"]["state"]].join(","))
      end
    end
  end
else
  service = Play.new(0, false).instance_variable_get(:@service)
  service.list_monetization_subscriptions(PACKAGE, page_size: 100).subscriptions.each do |product|
    product.base_plans.each do |plan|
      prices = plan.regional_configs.map { |c| [c.region_code, c.price] }
      prices += [["new", plan.other_regions_config.usd_price], ["new", plan.other_regions_config.eur_price]] if plan.other_regions_config
      prices.each do |country, price|
        puts(["CSV", "play", product.product_id, plan.base_plan_id, country, price&.currency_code,
              price && format("%d.%09d", price.units.to_i, price.nanos.to_i), "", "", plan.state].join(","))
      end
    end
  end
end
