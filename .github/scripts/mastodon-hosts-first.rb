# SPDX-FileCopyrightText: 2026 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Loaded into the interop Mastodon containers with RUBYOPT. Mastodon's HTTP
# client resolves with Resolv::DNS alone, so names mapped through Docker's
# --add-host entries reach it only when Resolv::Hosts is consulted first.
# Names found in /etc/hosts are answered from it; every other name still goes
# through DNS.

require 'resolv'

class Resolv
  class DNS
    alias aloha_interop_dns_getaddresses getaddresses

    def getaddresses(name)
      hosts = Resolv::Hosts.new.getaddresses(name.to_s)
      return aloha_interop_dns_getaddresses(name) if hosts.empty?

      hosts.map { |address| address.include?(':') ? Resolv::IPv6.create(address) : Resolv::IPv4.create(address) }
    end
  end
end
