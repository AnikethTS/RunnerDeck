output "public_ip" {
  value = google_compute_instance.runnerdeck.network_interface[0].access_config[0].nat_ip
}

output "ssh_tunnel" {
  value = "ssh -L 8090:127.0.0.1:8090 ubuntu@${google_compute_instance.runnerdeck.network_interface[0].access_config[0].nat_ip}"
}
