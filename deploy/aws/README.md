# Hosting the POS on AWS

One small server runs everything: MariaDB, the POS, and Caddy for HTTPS, as three containers. It is built for a single clinic, not for scale.

| Piece | What it is | Why |
| --- | --- | --- |
| Server | EC2 `t4g.micro` (1 GB, ARM), Amazon Linux 2023 | The cheapest size that runs the POS and its database comfortably |
| Data disk | Separate 10 GB encrypted disk mounted at `/data` | Holds the database, uploads, certificates and keys, and outlives the server |
| Address | Elastic IP with a Route 53 name | The name keeps working if the server is replaced |
| HTTPS | Caddy, with a free Let's Encrypt certificate it renews itself | No certificate to buy or remember |
| Backup | Daily snapshot of the data disk, 7 kept | Restores the POS to any of the last seven nights |
| Access | No SSH. AWS Systems Manager for a shell or a command | Nothing to attack but the web ports |

Running cost in `af-south-1`, on-demand, is roughly: server $8, public address $3.70, disks $2, snapshots under $1. About **$14 a month**. Paying for the server a year ahead (a Savings Plan) takes a few dollars off.

## First deployment

You need Docker, the AWS CLI signed in to the account, and a Route 53 zone for the name.

```sh
# 1. Build the image from the current commit and push it to a private registry.
IMAGE=$(deploy/aws/build-image.sh --push af-south-1 | tail -1)

# 2. Create the server.
aws cloudformation deploy --region af-south-1 \
  --stack-name fhc-pos \
  --template-file deploy/aws/pos-stack.yaml \
  --capabilities CAPABILITY_IAM \
  --parameter-overrides \
    ImageUri="$IMAGE" \
    DomainName=pos.example.org \
    HostedZoneId=Z0123456789ABCDEFGHIJ \
    VpcId=vpc-0123456789abcdef0 \
    SubnetId=subnet-0123456789abcdef0 \
    ImageId="$(aws ssm get-parameter --region af-south-1 \
      --name /aws/service/ami-amazon-linux-latest/al2023-ami-kernel-default-arm64 \
      --query Parameter.Value --output text)"
```

The server sets itself up in about five minutes: it creates the database, replaces the default admin password with a random one, and only then opens the site.

```sh
# 3. Read the admin password (username: admin), sign in, and change it.
aws ssm get-parameter --region af-south-1 --name /fhc-pos/admin-password \
  --with-decryption --query Parameter.Value --output text
```

After signing in: **Plugins** → install and enable the plugins you want, and set the company details under **Configuration**.

## Updating to a newer version

```sh
IMAGE=$(deploy/aws/build-image.sh --push af-south-1 | tail -1)
INSTANCE=$(aws cloudformation describe-stacks --region af-south-1 --stack-name fhc-pos \
  --query "Stacks[0].Outputs[?OutputKey=='InstanceId'].OutputValue" --output text)

aws ssm send-command --region af-south-1 --instance-ids "$INSTANCE" \
  --document-name AWS-RunShellScript \
  --parameters "commands=['docker run --rm --entrypoint cat $IMAGE /app/deploy/aws/pos-host.sh > /opt/pos/pos-host.sh','/opt/pos/pos-host.sh update $IMAGE']"
```

The POS is unavailable for a few seconds while its container is swapped. The database is not touched. If the new version changes the database, the sign-in page says so and the admin signs in once to apply it.

To go back, run the same command with the previous image name. The registry keeps the last five.

Do not change `ImageUri` or `ImageId` on the stack to update: that replaces the server. Leave the stack alone and use the command above.

## Looking at the server

```sh
aws ssm start-session --region af-south-1 --target "$INSTANCE"   # a shell
sudo /opt/pos/pos-host.sh status                                 # what is running
sudo docker logs --tail 100 pos-app                              # the POS's log
sudo tail -50 /var/log/pos-setup.log                             # first-boot setup
```

## Restoring a backup

Snapshots are listed under EC2 → Snapshots, tagged `pos-backup`. To restore: stop the server, create a volume from the snapshot in the same availability zone, detach the current data disk, attach the new one as `/dev/sdf`, and start the server.

## Removing it

`aws cloudformation delete-stack --stack-name fhc-pos` removes the server, address and DNS name. The data disk is not destroyed: a final snapshot of it is kept, and so are the daily ones, until you delete them.

## What is on the data disk

| Path | Contents |
| --- | --- |
| `/data/mysql` | The database |
| `/data/uploads` | Item pictures and the company logo |
| `/data/logs` | POS logs |
| `/data/caddy` | The HTTPS certificate |
| `/data/config/secrets.env` | Database passwords and the POS's encryption key, made on first start. Readable by root only. Losing it makes stored plugin keys unreadable |
