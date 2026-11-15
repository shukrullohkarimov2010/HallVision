"""Creates the dev bucket in the local S3 (moto) server. Usage: python create_bucket.py <endpoint> <bucket>"""
import sys

import boto3

endpoint, bucket = sys.argv[1], sys.argv[2]
s3 = boto3.client("s3", endpoint_url=endpoint, aws_access_key_id="hv", aws_secret_access_key="hvsecret", region_name="us-east-1")
if bucket not in [b["Name"] for b in s3.list_buckets()["Buckets"]]:
    s3.create_bucket(Bucket=bucket)
print(f"bucket {bucket} ready")
