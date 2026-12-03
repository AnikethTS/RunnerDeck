output "public_ip" {
  value = aws_instance.runnerdeck.public_ip
}

output "ssh_tunnel" {
  value = "ssh -i KEY.pem -L 8090:127.0.0.1:8090 ubuntu@${aws_instance.runnerdeck.public_ip}"
}
