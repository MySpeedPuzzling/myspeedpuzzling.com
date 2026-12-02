# frozen_string_literal: true

# App Store Connect helpers for the listing workflow (.github/workflows/store-listings.yml,
# docs/features/mobile-apps/store/updating-listings.md). Runs with fastlane's Spaceship from the Gemfile next to it:
#
#   ASC_API_KEY_JSON=<key.json> bundle exec ruby app_store.rb status                 # live version + the one being prepared
#   ASC_API_KEY_JSON=<key.json> bundle exec ruby app_store.rb status --require-edit  # exit 1 when nothing is being prepared
#   ASC_API_KEY_JSON=<key.json> bundle exec ruby app_store.rb promo                  # dry run: promotional text, store vs repo
#   ASC_API_KEY_JSON=<key.json> bundle exec ruby app_store.rb promo --write          # update it on the LIVE version
#
# Why not `fastlane deliver --edit_live`: in fastlane 2.242.0 it crashes (the version localizations stay nil and go to
# QueueWorker#batch_enqueue), and it would also push description, URLs and release notes. The promotional text is the
# one listing field Apple lets you change at any time without a new version or review (research D §1); this script
# changes that field and nothing else. Every other field goes up with a version (`deliver`, scope "version").
#
# ASC_API_KEY_JSON = path to a fastlane API key JSON ({"key_id", "issuer_id", "key"}), written by the workflow from
# the `app-store` environment's secrets. The key is never printed.

require "optparse"
require "spaceship"

BUNDLE_ID = "com.myspeedpuzzling.app"
METADATA = File.expand_path("../../ios/fastlane/metadata", __dir__)

command = ARGV.shift
options = { write: false, require_edit: false }
OptionParser.new do |o|
  o.on("--write", "promo: update the store (default: dry run)") { options[:write] = true }
  o.on("--require-edit", "status: fail when no version is being prepared") { options[:require_edit] = true }
end.parse!(ARGV)
abort("usage: app_store.rb status [--require-edit] | promo [--write]") unless %w[status promo].include?(command)

key_path = ENV.fetch("ASC_API_KEY_JSON", "")
abort("ASC_API_KEY_JSON (path to the API key JSON) is not set") if key_path.empty?
Spaceship::ConnectAPI.token = Spaceship::ConnectAPI::Token.from_json_file(key_path)

app = Spaceship::ConnectAPI::App.find(BUNDLE_ID)
abort("App Store Connect has no app #{BUNDLE_ID} visible to this key") unless app
platform = Spaceship::ConnectAPI::Platform::IOS
live = app.get_live_app_store_version(platform: platform)
edit = app.get_edit_app_store_version(platform: platform)

def describe(version)
  version ? "#{version.version_string} (#{version.app_store_state})" : "none"
end

puts("App Store live version:  #{describe(live)}")
puts("version being prepared:  #{describe(edit)}")

if command == "status"
  if options[:require_edit] && edit.nil?
    abort("No version is being prepared. Create it first: App Store Connect -> the app -> iOS App -> (+) next to " \
          "the version, with the number from ios/project.yml MARKETING_VERSION. This workflow never creates one.")
  end
  exit(0)
end

# promo
if live.nil?
  puts("No live version yet: the promotional text goes up with the first version (workflow scope \"version\").")
  exit(options[:write] ? 1 : 0)
end

store_locales = []
changed = 0
live.get_app_store_version_localizations.each do |localization|
  locale = localization.locale
  store_locales << locale
  file = File.join(METADATA, locale, "promotional_text.txt")
  unless File.exist?(file)
    puts("#{locale}: the repo has no promotional_text.txt - left as it is")
    next
  end
  wanted = File.read(file, encoding: "UTF-8").strip
  current = localization.promotional_text.to_s.strip
  if wanted == current
    puts("#{locale}: unchanged")
    next
  end
  changed += 1
  puts("#{locale}: changes")
  puts("  store: #{current}")
  puts("  repo:  #{wanted}")
  localization.update(attributes: { promotional_text: wanted }) if options[:write]
end

missing = Dir.children(METADATA).select { |d| File.exist?(File.join(METADATA, d, "promotional_text.txt")) } - store_locales
unless missing.empty?
  puts("Not on the live version (added with the next version): #{missing.sort.join(', ')}")
end

if options[:write]
  puts("#{changed} locale(s) updated on #{live.version_string} - live within minutes, no review")
else
  puts("dry run: #{changed} locale(s) would change; run with --write (workflow mode \"upload\") to update them")
end
